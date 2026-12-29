<?php

/**
 * Punti di calore dei satelliti (NASA FIRMS, vedi
 * python-service/app/core/hotspots.py): incendi, esplosioni, torce, altiforni.
 *
 * Gli ultimi sette giorni si leggono senza chiave; per le date passate serve la
 * chiave gratuita (Impostazioni). Ciò che si legge resta nello studio: serve
 * alla cronologia, ai rapporti e a riconoscere le sorgenti che bruciano sempre.
 */
final class Hotspots
{
    public const MAX_DAYS = 7;
    /** Un punto vicino a uno già noto è la stessa sorgente: il centro del pixel si sposta. */
    public const SAME_M = 1500;
    /** Due punti così vicini fanno parte dello stesso luogo caldo. */
    private const PLACE_M = 1000;
    /** Una sorgente vista negli ultimi giorni non è una novità. */
    private const KNOWN_DAYS = 30;
    public const CONFIDENCE = ['low' => 'bassa', 'nominal' => 'normale', 'high' => 'alta'];

    /**
     * @param array{area?:string, margin_m?:mixed, days?:mixed, from?:string, to?:string} $p
     * @return array risposta del servizio, con il riquadro letto
     */
    public static function read(array $study, array $p): array
    {
        [$name, $bbox] = StudyArea::pick($study, (string) ($p['area'] ?? 'study'), max(0, min(50000, (float) ($p['margin_m'] ?? 0))));
        $payload = ['bbox' => $bbox];
        if (!empty($p['from'])) {
            $payload += ['date_from' => self::date($p['from']), 'date_to' => self::date(($p['to'] ?? '') ?: gmdate('Y-m-d')), 'key' => (string) AppSettings::get('firms_map_key')];
            if ($payload['key'] === '') {
                throw new InvalidArgumentException('Per le date passate serve la chiave gratuita di NASA FIRMS: si chiede sul sito e si mette in Impostazioni.');
            }
        } else {
            $payload['days'] = max(1, min(self::MAX_DAYS, (int) ($p['days'] ?? self::MAX_DAYS)));
        }
        $r = (new PythonServiceClient())->post('/sources/hotspots', $payload, 300);
        self::store((int) $study['id'], $r['hotspots'], $r['errors'] ? null : $bbox);
        return $r + ['bbox' => $bbox, 'area_name' => $name];
    }

    private static function date(mixed $v): string
    {
        return iso_date($v) ?? throw new InvalidArgumentException('Data non valida.');
    }

    /** @param array|null $bbox riquadro letto per intero: i suoi punti già salvati, degli stessi passaggi, si sostituiscono */
    public static function store(int $studyId, array $points, ?array $bbox = null): void
    {
        $db = Database::get();
        $insert = $db->prepare('INSERT OR IGNORE INTO hotspots (study_id, time, satellite, lat, lon, frp_mw, confidence, night) VALUES (:s, :t, :sat, :la, :lo, :f, :c, :n)');
        Database::atomic(function () use ($db, $insert, $studyId, $points, $bbox) {
            if ($bbox) {
                // Dopo qualche mese la NASA rielabora i passaggi e i punti si spostano di
                // poco: senza togliere quelli di prima ogni rilevamento conterebbe per due.
                $old = $db->prepare('DELETE FROM hotspots WHERE study_id = :s AND time = :t AND satellite = :sat AND lon BETWEEN :w AND :e AND lat BETWEEN :so AND :n');
                foreach (array_unique(array_map(fn($h) => $h['time'] . '|' . $h['satellite'], $points)) as $pass) {
                    [$time, $satellite] = explode('|', $pass, 2);
                    $old->execute([':s' => $studyId, ':t' => $time, ':sat' => $satellite, ':w' => $bbox[0], ':e' => $bbox[2], ':so' => $bbox[1], ':n' => $bbox[3]]);
                }
            }
            foreach ($points as $h) {
                $insert->execute([':s' => $studyId, ':t' => $h['time'], ':sat' => $h['satellite'], ':la' => $h['lat'], ':lo' => $h['lon'], ':f' => $h['frp_mw'], ':c' => $h['confidence'], ':n' => $h['night'] ? 1 : 0]);
            }
        });
    }

    /** Punti già letti per lo studio. */
    public static function stored(int $studyId, ?string $from = null, ?string $to = null): array
    {
        $stmt = Database::get()->prepare('SELECT time, satellite, lat, lon, frp_mw, confidence, night FROM hotspots WHERE study_id = :s AND time >= :f AND time < :t ORDER BY time');
        $stmt->execute([':s' => $studyId, ':f' => $from ?? '0000', ':t' => $to ? $to . 'T99' : '9999']);
        return $stmt->fetchAll();
    }

    /** Riepilogo per giorno (UTC): rilevamenti e potenza massima. */
    public static function days(int $studyId, ?string $from = null, ?string $to = null): array
    {
        $stmt = Database::get()->prepare('SELECT substr(time, 1, 10) AS date, COUNT(*) AS count, MAX(frp_mw) AS frp_mw, SUM(night) AS night
            FROM hotspots WHERE study_id = :s AND time >= :f AND time < :t GROUP BY 1 ORDER BY 1 DESC');
        $stmt->execute([':s' => $studyId, ':f' => $from ?? '0000', ':t' => $to ? $to . 'T99' : '9999']);
        return array_map(fn($r) => ['date' => $r['date'], 'count' => (int) $r['count'], 'frp_mw' => (float) $r['frp_mw'], 'night' => (int) $r['night']], $stmt->fetchAll());
    }

    /**
     * Punti raccolti in luoghi: due punti a meno di PLACE_M stanno nello stesso
     * luogo, e così il fronte di un incendio resta uno solo. Un luogo caldo in
     * giorni diversi e lontani fra loro è di solito un impianto o un vulcano.
     */
    public static function places(array $points): array
    {
        // Caselle con la diagonale di PLACE_M: chi sta nella stessa è di sicuro nello
        // stesso luogo, e fra due caselle vicine basta trovare una coppia. Così anche
        // un vulcano letto per anni, migliaia di punti in tre chilometri, è svelto.
        $side = self::PLACE_M / 111320 / 1.45;
        $scale = fn(int $row) => max(0.02, cos(deg2rad(($row + 0.5) * $side)));
        $grid = [];
        foreach ($points as $i => $h) {
            $row = (int) floor($h['lat'] / $side);
            $grid[$row][(int) floor($h['lon'] * $scale($row) / $side)][] = $i;
        }
        $near = function (array $a, array $b) use ($points): bool {
            foreach ($a as $i) {
                foreach ($b as $j) {
                    if (GisExport::distanceM([(float) $points[$i]['lon'], (float) $points[$i]['lat']], [(float) $points[$j]['lon'], (float) $points[$j]['lat']]) <= self::PLACE_M) {
                        return true;
                    }
                }
            }
            return false;
        };
        $place = $done = [];
        foreach ($grid as $row0 => $cells) {
            foreach ($cells as $col0 => $members) {
                if (isset($done[$row0][$col0])) {
                    continue;
                }
                $done[$row0][$col0] = true;
                $first = $members[0];
                for ($queue = [[$row0, $col0]]; $queue;) {
                    [$row, $col] = array_pop($queue);
                    foreach ($grid[$row][$col] as $i) {
                        $place[$i] = $first;
                    }
                    for ($r = $row - 2; $r <= $row + 2; $r++) {
                        // La stessa longitudine cade in colonne diverse da una riga all'altra.
                        $c0 = (int) floor(($col + 0.5) / $scale($row) * $scale($r));
                        for ($c = $c0 - 3; $c <= $c0 + 3; $c++) {
                            if (isset($grid[$r][$c]) && !isset($done[$r][$c]) && $near($grid[$row][$col], $grid[$r][$c])) {
                                $done[$r][$c] = true;
                                $queue[] = [$r, $c];
                            }
                        }
                    }
                }
            }
        }
        $groups = [];
        foreach ($place as $i => $first) {
            $groups[$first][] = $points[$i];
        }
        $out = array_map(function (array $g): array {
            $times = array_column($g, 'time');
            $order = array_flip(array_keys(self::CONFIDENCE));
            return ['lat' => round(array_sum(array_column($g, 'lat')) / count($g), 5), 'lon' => round(array_sum(array_column($g, 'lon')) / count($g), 5),
                'count' => count($g), 'days' => count(array_unique(array_map(fn($t) => substr($t, 0, 10), $times))), 'frp_mw' => (float) max(array_column($g, 'frp_mw')),
                'first' => min($times), 'last' => max($times), 'confidence' => array_search(max(array_map(fn($h) => $order[$h['confidence']] ?? 0, $g)), $order, true)];
        }, array_values($groups));
        usort($out, fn($a, $b) => [$b['frp_mw'], $a['first']] <=> [$a['frp_mw'], $b['first']]);
        return $out;
    }

    /**
     * Lettura della sorveglianza: un alert per le sorgenti che prima non c'erano.
     * @return array{0:string, 1:?string} riga per il log ('' se non c'è niente da dire) e, se un sensore non ha risposto, quale
     */
    public static function watch(array $w): array
    {
        // Due giorni bastano se l'ultima lettura è di poche ore fa; dopo un fermo si torna indietro.
        $gap = $w['last_ok_at'] ? (time() - strtotime($w['last_ok_at'] . ' UTC')) / 86400 : 0;
        $r = (new PythonServiceClient())->post('/sources/hotspots', ['bbox' => $w['bbox'], 'days' => max(2, min(self::MAX_DAYS, (int) ceil($gap) + 1))], 180);
        $warning = $r['errors'] ? implode(' ', $r['errors']) : null;
        // Punti e alert insieme: se si salvassero solo i primi, al giro dopo sarebbero
        // già noti e l'alert non partirebbe più.
        $new = Database::atomic(function () use ($w, $r): ?array {
            $now = SourceWatch::find($w['study_id'], 'hotspots');
            if (!$now || $now['bbox'] !== $w['bbox']) {
                return null; // spenta, o spostata, durante la lettura
            }
            $new = self::unseen($r['hotspots'], self::stored($w['study_id'], gmdate('Y-m-d', time() - self::KNOWN_DAYS * 86400)));
            self::store($w['study_id'], $r['hotspots'], $r['errors'] ? null : $w['bbox']);
            // La prima lettura dice com'è di solito, non che cosa è cambiato.
            if ($new && $w['last_ok_at'] !== null) {
                Alert::create($w['study_id'], null, null, self::sentence($new));
            }
            return $new;
        });
        return [$new ? count($new) . ($w['last_ok_at'] === null ? ' punti di calore già presenti alla prima lettura.' : ' punti di calore nuovi.') : '', $warning];
    }

    /** Punti attendibili e lontani da ogni sorgente già nota. */
    public static function unseen(array $points, array $known): array
    {
        // Un punto incerto non avvisa, e quindi nemmeno rende nota la sorgente: un
        // incendio spesso comincia così, e quando cresce deve far partire l'alert.
        $known = array_filter($known, fn($k) => $k['confidence'] !== 'low');
        return array_values(array_filter($points, function (array $h) use ($known): bool {
            if ($h['confidence'] === 'low') {
                return false; // riflessi del sole, bordi di nuvole
            }
            foreach ($known as $k) {
                if (abs($h['lat'] - $k['lat']) < 0.02 && GisExport::distanceM([$h['lon'], $h['lat']], [(float) $k['lon'], (float) $k['lat']]) <= self::SAME_M) {
                    return false;
                }
            }
            return true;
        }));
    }

    private static function sentence(array $new): string
    {
        $times = array_column($new, 'time');
        $max = max(array_column($new, 'frp_mw'));
        $n = count($new);
        return 'Punti di calore: ' . ($n === 1 ? 'un rilevamento' : "$n rilevamenti") . ' dove negli ultimi ' . self::KNOWN_DAYS . ' giorni non ce n\'erano, '
            . ($n === 1 ? 'alle ' : 'l\'ultimo alle ') . gmdate('H:i \U\T\C \d\e\l d/m/Y', strtotime(max($times))) . ', potenza massima ' . str_replace('.', ',', (string) round($max, 1))
            . ' MW (NASA FIRMS, pixel di 375 m). Può essere un incendio, ma anche un\'esplosione, una torcia o un tetto rovente: da verificare.';
    }

    public static function clear(int $studyId): void
    {
        Database::get()->prepare('DELETE FROM hotspots WHERE study_id = :s')->execute([':s' => $studyId]);
    }

    public static function csv(array $points): string
    {
        return Csv::make(['ora_utc', 'satellite', 'lat', 'lon', 'potenza_mw', 'confidenza', 'di_notte'],
            array_map(fn($h) => [$h['time'], $h['satellite'], (float) $h['lat'], (float) $h['lon'], (float) $h['frp_mw'], self::CONFIDENCE[$h['confidence']] ?? $h['confidence'], $h['night'] ? 'sì' : 'no'], $points));
    }
}
