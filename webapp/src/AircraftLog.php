<?php

/**
 * Aerei con il transponder acceso sopra un'area (adsb.lol, vedi
 * python-service/app/core/aircraft.py): chi c'è adesso e, se lo si chiede, il
 * registro di chi è passato.
 *
 * Il registro tiene una riga per velivolo e per giorno, non la traccia: su una
 * base dice chi la frequenta, senza diventare un archivio di spostamenti.
 * L'assenza non prova niente: molti velivoli militari volano con il
 * transponder spento, e a terra quasi tutti lo spengono.
 */
final class AircraftLog
{
    public const KEEP_DAYS = 365;
    /** Di quanto si può allargare l'area, per lato: oltre, il servizio non risponde per intero. */
    public const MAX_MARGIN_M = 50000;

    /** Velivoli nel riquadro in questo momento. */
    public static function now(array $bbox): array
    {
        return (new PythonServiceClient())->post('/sources/aircraft', ['bbox' => $bbox], 45);
    }

    /** Una lettura per il registro (vedi SourceWatch::runDue). @return string riga per il log, '' se non c'è niente da dire */
    public static function sample(array $watch): string
    {
        $found = self::now($watch['bbox'])['aircraft'];
        $new = self::record($watch['study_id'], $found);
        return $new ? "$new velivoli nuovi oggi." : '';
    }

    /** @return int velivoli non ancora visti oggi */
    public static function record(int $studyId, array $aircraft, ?int $time = null): int
    {
        $db = Database::get();
        $now = gmdate('Y-m-d H:i:s', $time ?? time());
        // Un velivolo letto più volte nel giorno: nominativo e altro possono mancare
        // in una lettura e arrivare nella dopo.
        $upsert = $db->prepare('INSERT INTO aircraft_sightings (study_id, date, hex, first_seen, last_seen, callsign, registration, type, description, operator, military, ground, min_altitude_m, lat, lon)
            VALUES (:s, :d, :h, :t, :t, :c, :r, :ty, :de, :o, :m, :g, :a, :la, :lo)
            ON CONFLICT (study_id, date, hex) DO UPDATE SET last_seen = excluded.last_seen, samples = samples + 1,
                callsign = COALESCE(excluded.callsign, callsign), registration = COALESCE(excluded.registration, registration), type = COALESCE(excluded.type, type),
                description = COALESCE(excluded.description, description), operator = COALESCE(excluded.operator, operator),
                military = MAX(military, excluded.military), ground = MAX(ground, excluded.ground),
                min_altitude_m = MIN(COALESCE(min_altitude_m, excluded.min_altitude_m), COALESCE(excluded.min_altitude_m, min_altitude_m)),
                lat = excluded.lat, lon = excluded.lon');
        $seen = $db->prepare('SELECT COUNT(*) FROM aircraft_sightings WHERE study_id = :s AND date = :d');
        $count = function () use ($seen, $studyId, $now): int {
            $seen->execute([':s' => $studyId, ':d' => substr($now, 0, 10)]);
            return (int) $seen->fetchColumn();
        };
        $before = $count();
        $db->beginTransaction();
        try {
            foreach ($aircraft as $a) {
                $upsert->execute([
                    ':s' => $studyId, ':d' => substr($now, 0, 10), ':h' => $a['hex'], ':t' => $now, ':c' => $a['callsign'], ':r' => $a['registration'],
                    ':ty' => $a['type'], ':de' => $a['description'], ':o' => $a['operator'], ':m' => $a['military'] ? 1 : 0, ':g' => $a['on_ground'] ? 1 : 0,
                    ':a' => $a['altitude_m'], ':la' => $a['lat'], ':lo' => $a['lon'],
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $count() - $before;
    }

    /** Righe del registro, dalle più recenti; con $militaryFirst, prima i militari di tutto il periodo. */
    public static function rows(int $studyId, ?string $from = null, ?string $to = null, bool $militaryOnly = false, int $limit = 1000, bool $militaryFirst = false): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM aircraft_sightings WHERE study_id = :s AND date >= :f AND date <= :t'
            . ($militaryOnly ? ' AND military = 1' : '') . ' ORDER BY ' . ($militaryFirst ? 'military DESC, ' : '') . 'date DESC, military DESC, first_seen DESC LIMIT ' . max(1, $limit));
        $stmt->execute([':s' => $studyId, ':f' => $from ?? '0000', ':t' => $to ?? '9999']);
        return $stmt->fetchAll();
    }

    public static function count(int $studyId, ?string $from = null, ?string $to = null, bool $militaryOnly = false): int
    {
        $stmt = Database::get()->prepare('SELECT COUNT(*) FROM aircraft_sightings WHERE study_id = :s AND date >= :f AND date <= :t' . ($militaryOnly ? ' AND military = 1' : ''));
        $stmt->execute([':s' => $studyId, ':f' => $from ?? '0000', ':t' => $to ?? '9999']);
        return (int) $stmt->fetchColumn();
    }

    /** Riepilogo per giorno: velivoli, militari, a terra. */
    public static function days(int $studyId, ?string $from = null, ?string $to = null): array
    {
        $stmt = Database::get()->prepare("SELECT date, COUNT(*) AS total, SUM(military) AS military, SUM(ground) AS ground,
                GROUP_CONCAT(CASE WHEN military = 1 THEN COALESCE(type, '?') END) AS military_types
            FROM aircraft_sightings WHERE study_id = :s AND date >= :f AND date <= :t GROUP BY date ORDER BY date DESC");
        $stmt->execute([':s' => $studyId, ':f' => $from ?? '0000', ':t' => $to ?? '9999']);
        return array_map(function (array $r): array {
            $types = array_count_values(array_filter(explode(',', (string) $r['military_types'])));
            arsort($types);
            return ['date' => $r['date'], 'total' => (int) $r['total'], 'military' => (int) $r['military'], 'ground' => (int) $r['ground'], 'types' => $types];
        }, $stmt->fetchAll());
    }

    /** Chi torna più spesso: giorni diversi in cui lo stesso velivolo è stato visto. */
    public static function regulars(int $studyId, string $from, int $limit = 20): array
    {
        $stmt = Database::get()->prepare("SELECT hex, MAX(registration) AS registration, MAX(type) AS type, MAX(description) AS description, MAX(military) AS military,
                COUNT(*) AS days, SUM(ground) AS ground_days, MAX(date) AS last, GROUP_CONCAT(DISTINCT callsign) AS callsigns
            FROM aircraft_sightings WHERE study_id = :s AND date >= :f GROUP BY hex HAVING days > 1 ORDER BY days DESC, last DESC LIMIT " . max(1, $limit));
        $stmt->execute([':s' => $studyId, ':f' => $from]);
        return $stmt->fetchAll();
    }

    public static function purge(): void
    {
        Database::get()->prepare('DELETE FROM aircraft_sightings WHERE date < :d')->execute([':d' => gmdate('Y-m-d', time() - self::KEEP_DAYS * 86400)]);
    }

    public static function clear(int $studyId): void
    {
        Database::get()->prepare('DELETE FROM aircraft_sightings WHERE study_id = :s')->execute([':s' => $studyId]);
    }

    public static function csv(array $rows): string
    {
        return Csv::make(['data_utc', 'primo_avvistamento_utc', 'ultimo_avvistamento_utc', 'letture', 'icao24', 'nominativo', 'marche', 'tipo', 'descrizione', 'operatore', 'militare', 'visto_a_terra', 'quota_minima_m', 'lat', 'lon'],
            array_map(fn($r) => [$r['date'], $r['first_seen'], $r['last_seen'], (int) $r['samples'], $r['hex'], $r['callsign'], $r['registration'], $r['type'], $r['description'], $r['operator'],
                $r['military'] ? 'sì' : 'no', $r['ground'] ? 'sì' : 'no', $r['min_altitude_m'], (float) $r['lat'], (float) $r['lon']], $rows));
    }
}
