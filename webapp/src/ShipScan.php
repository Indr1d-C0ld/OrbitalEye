<?php

/**
 * Navi viste dal radar Sentinel-1 in un passaggio (metodo in
 * python-service/app/core/ships.py). Le trova anche di notte, sotto le nuvole e
 * con l'AIS spento: quali trasmettono si controlla poi su un servizio AIS.
 */
final class ShipScan
{
    /** Il passo dei dati Sentinel-1, e il lato massimo di una richiesta (2500 pixel). */
    public const PIXEL_M = 10;
    public const MAX_SIDE_M = 25000;
    /** Sotto, non resta abbastanza mare attorno per dire che cosa è normale. */
    public const MIN_SIDE_M = 3000;
    private const TIMEOUT = 900;

    public static function forStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM ship_scans WHERE study_id = :s ORDER BY pass_at DESC, id DESC');
        $stmt->execute([':s' => $studyId]);
        return array_map([self::class, 'decode'], $stmt->fetchAll());
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM ship_scans WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? self::decode($row) : null;
    }

    private static function decode(array $row): array
    {
        $json = fn(string $k) => json_decode($row[$k . '_json'], true);
        return ['id' => (int) $row['id'], 'study_id' => (int) $row['study_id'], 'area_name' => $row['area_name'], 'pass_at' => $row['pass_at'],
            'bbox' => $json('bbox'), 'plan' => $json('plan'), 'stats' => $json('stats'), 'ships' => $json('ships'), 'paths' => $json('paths'), 'created_at' => $row['created_at']];
    }

    /** @return array{0:string, 1:array} nome dell'area e richiesta per il servizio di analisi */
    private static function payload(array $study, array $p): array
    {
        $margin = max(0, min(10000, (float) ($p['margin_m'] ?? 0)));
        [$name, $bbox] = StudyArea::pick($study, (string) ($p['area'] ?? 'study'), $margin);
        $bbox = StudyArea::grow($bbox, max(0, (self::MIN_SIDE_M - min(ImageGrid::ground($bbox))) / 2 + 1));
        [$width, $height] = ImageGrid::ground($bbox);
        if (max($width, $height) > self::MAX_SIDE_M) {
            throw new InvalidArgumentException(sprintf('Area troppo grande: %.1f × %.1f km, il massimo è %d km per lato. Scegli una zona o un margine più piccoli.',
                $width / 1000, $height / 1000, self::MAX_SIDE_M / 1000));
        }
        [$w, $h] = ImageGrid::sizeForResolution($bbox, self::PIXEL_M);
        $when = $p['when'] ?? null;
        if ($when !== null && (!is_string($when) || !preg_match('/^\d{4}-\d{2}-\d{2}T[\d:.]+Z$/', $when))) {
            throw new InvalidArgumentException('Passaggio non valido.');
        }
        return [$name, ['bbox' => $bbox, 'width' => $w, 'height' => $h, 'px_m' => $width / $w, 'py_m' => $height / $h, 'when' => $when]];
    }

    /** Passaggi disponibili e costo, senza scaricare niente. */
    public static function plan(array $study, array $p): array
    {
        return (new PythonServiceClient())->post('/sources/ships/plan', self::payload($study, $p)[1], 120);
    }

    /** Lavoro "ships". */
    public static function run(array $p, ?callable $progress = null): array
    {
        $progress = $progress ?? fn() => null;
        $study = Study::find((int) ($p['study_id'] ?? 0));
        if (!$study) {
            throw new InvalidArgumentException('Studio non trovato');
        }
        [$name, $payload] = self::payload($study, $p);
        $progress(10, 'Lettura del passaggio radar e di quelli prima, e ricerca delle navi…');
        $r = (new PythonServiceClient())->post('/sources/ships', $payload + ['time_budget_s' => self::TIMEOUT - 60], self::TIMEOUT);
        $progress(95, 'Salvataggio…');
        $db = Database::get();
        try {
            $db->prepare('INSERT INTO ship_scans (study_id, area_name, pass_at, bbox_json, plan_json, stats_json, ships_json, paths_json) VALUES (:s, :n, :t, :b, :p, :st, :sh, :pa)')
                ->execute([':s' => (int) $study['id'], ':n' => $name, ':t' => $r['plan']['pass']['datetime'], ':b' => json_encode($payload['bbox']), ':p' => json_encode($r['plan']),
                    ':st' => json_encode($r['stats']), ':sh' => json_encode($r['ships']), ':pa' => json_encode($r['paths'])]);
        } catch (Throwable $e) {
            Comparison::deleteResultFiles(json_encode($r['paths']));
            throw Study::find((int) $study['id']) ? $e : new RuntimeException('Lo studio è stato eliminato durante la ricerca.', 0, $e);
        }
        $id = (int) $db->lastInsertId();
        Study::touch((int) $study['id']);
        return ['scan_id' => $id];
    }

    public static function delete(int $id): void
    {
        if ($scan = self::find($id)) {
            Database::get()->prepare('DELETE FROM ship_scans WHERE id = :id')->execute([':id' => $id]);
            Comparison::deleteResultFiles(json_encode($scan['paths']));
        }
    }

    /** "12 navi, 3 punti fissi" */
    public static function summary(array $scan): string
    {
        ['moving' => $n, 'fixed' => $f] = $scan['stats'];
        return ($n === 1 ? 'una nave' : "$n navi") . ($f ? ', ' . ($f === 1 ? 'un punto fisso' : "$f punti fissi") : '');
    }

    public static function csv(array $scan): string
    {
        return Csv::make(['passaggio_utc', 'lat', 'lon', 'lunghezza_m', 'larghezza_m', 'asse_gradi', 'contrasto_db', 'gia_presente', 'vicino_a_riva'],
            array_map(fn($s) => [$scan['pass_at'], (float) $s['lat'], (float) $s['lon'], $s['length_m'], $s['width_m'], $s['axis_deg'], (float) $s['contrast_db'],
                $s['fixed'] ? 'sì' : 'no', $s['near_shore'] ? 'sì' : 'no'], $scan['ships']));
    }
}
