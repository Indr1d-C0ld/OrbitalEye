<?php

/**
 * Mappe dei danni dal radar Sentinel-1: dove, dopo una data, l'eco degli edifici
 * è cambiata più di quanto oscillasse nell'anno prima (metodo PWTT, vedi
 * python-service/app/core/radar_damage.py). Il radar vede di notte e attraverso
 * le nuvole, ma misura un cambiamento, non la sua causa.
 */
final class DamageMap
{
    /** Pixel in metri: il passo dei dati Sentinel-1. */
    public const PIXEL_M = 10;
    /** Lato massimo dell'area. Oltre, i passaggi da leggere costano troppo. */
    public const MAX_SIDE_M = 15000;
    /**
     * Lato minimo. Sotto i 64 pixel ImageGrid infittisce la griglia: ogni pixel
     * radar si ripeterebbe più volte, e i filtri del metodo non filtrerebbero nulla.
     */
    public const MIN_SIDE_M = 640;
    /** Con 300 unità al minuto, una mappa grande ne richiede da sola una decina di minuti. */
    private const TIMEOUT = 1800;

    /**
     * Precisione e completezza misurate dagli autori del metodo su edifici
     * verificati a mano (README di github.com/oballinger/PWTT).
     */
    public const ACCURACY = ['2' => [39, 98], '3.3' => [70, 82], '4' => [78, 63], '5' => [82, 32]];

    public static function forStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM damage_maps WHERE study_id = :s ORDER BY id DESC');
        $stmt->execute([':s' => $studyId]);
        return array_map([self::class, 'decode'], $stmt->fetchAll());
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM damage_maps WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? self::decode($row) : null;
    }

    private static function decode(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'study_id' => (int) $row['study_id'], 'title' => $row['title'], 'event_date' => $row['event_date'],
            'bbox' => json_decode($row['bbox_json'], true), 'plan' => json_decode($row['plan_json'], true),
            'stats' => json_decode($row['stats_json'], true), 'paths' => json_decode($row['paths_json'], true), 'created_at' => $row['created_at'],
        ];
    }

    /** Richiesta per il servizio di analisi. */
    private static function payload(array $study, array $p): array
    {
        $area = StudyArea::choices($study)[(string) ($p['area'] ?? 'study')] ?? null;
        if (!$area) {
            throw new InvalidArgumentException('Area non trovata: lo studio non ha un\'area o la zona è stata eliminata.');
        }
        $event = (string) ($p['event'] ?? '');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $event);
        if (!$date || $date->format('Y-m-d') !== $event) {
            throw new InvalidArgumentException('Indica la data dell\'evento.');
        }
        $margin = max(0, min(5000, (float) ($p['margin_m'] ?? 0)));
        $bbox = StudyArea::bbox($area['ring']);
        // Un metro in più: gli arrotondamenti non devono riportarla sotto.
        $bbox = StudyArea::grow($bbox, max($margin, (self::MIN_SIDE_M - min(ImageGrid::ground($bbox))) / 2 + 1));
        [$width, $height] = ImageGrid::ground($bbox);
        if (max($width, $height) > self::MAX_SIDE_M) {
            throw new InvalidArgumentException(sprintf('Area troppo grande: %.1f × %.1f km, il massimo è %d km per lato. Scegli una zona più piccola.',
                $width / 1000, $height / 1000, self::MAX_SIDE_M / 1000));
        }
        [$w, $h] = ImageGrid::sizeForResolution($bbox, self::PIXEL_M);
        return [
            'bbox' => $bbox, 'event' => $event, 'width' => $w, 'height' => $h, 'px_m' => $width / $w, 'py_m' => $height / $h,
            'post_months' => max(1, min(6, (int) ($p['post_months'] ?? 2))),
            'built_mask' => ($p['built_mask'] ?? true) !== false,
        ];
    }

    /** Passaggi disponibili e costo, senza scaricare niente. */
    public static function plan(array $study, array $p): array
    {
        return (new PythonServiceClient())->post('/monitor/damage/plan', self::payload($study, $p), 120);
    }

    /** Lavoro "damage". */
    public static function run(array $p, ?callable $progress = null): array
    {
        $progress = $progress ?? fn() => null;
        $study = Study::find((int) ($p['study_id'] ?? 0));
        if (!$study) {
            throw new InvalidArgumentException('Studio non trovato');
        }
        $payload = self::payload($study, $p);
        $progress(10, 'Lettura dei passaggi radar di un anno e calcolo: può richiedere diversi minuti…');
        $result = (new PythonServiceClient())->post('/monitor/damage', $payload + ['time_budget_s' => self::TIMEOUT - 60], self::TIMEOUT);
        $progress(95, 'Salvataggio…');
        $title = is_string($p['title'] ?? null) ? trim($p['title']) : '';
        $db = Database::get();
        try {
            $db->prepare('INSERT INTO damage_maps (study_id, title, event_date, bbox_json, plan_json, stats_json, paths_json) VALUES (:s, :t, :e, :b, :p, :st, :pa)')
                ->execute([
                    ':s' => (int) $study['id'], ':t' => mb_substr($title !== '' ? $title : 'Danni dal ' . format_date_it($payload['event']), 0, 120),
                    ':e' => $payload['event'], ':b' => json_encode($payload['bbox']),
                    ':p' => json_encode($result['plan'] + ['t_per_level' => $result['t_per_level'], 'post_months' => $payload['post_months']]),
                    ':st' => json_encode($result['stats']), ':pa' => json_encode($result['paths']),
                ]);
        } catch (Throwable $e) {
            Comparison::deleteResultFiles(json_encode($result['paths']));
            throw Study::find((int) $study['id']) ? $e : new RuntimeException('Lo studio è stato eliminato durante il calcolo.', 0, $e);
        }
        $id = (int) $db->lastInsertId();
        Study::touch((int) $study['id']);
        return ['damage_id' => $id];
    }

    public static function delete(int $id): void
    {
        if ($map = self::find($id)) {
            Database::get()->prepare('DELETE FROM damage_maps WHERE id = :id')->execute([':id' => $id]);
            Comparison::deleteResultFiles(json_encode($map['paths']));
        }
    }

    /** File di tutte le mappe, o di uno studio, come JSON (vedi Comparison::deleteResultFiles). */
    public static function resultFiles(?int $studyId = null): array
    {
        $stmt = Database::get()->prepare('SELECT paths_json FROM damage_maps' . ($studyId ? ' WHERE study_id = :s' : ''));
        $stmt->execute($studyId ? [':s' => $studyId] : []);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** I numeri della soglia scelta (predefinita: quella proposta per questa mappa). */
    public static function atThreshold(array $map, ?float $threshold = null): ?array
    {
        foreach ($map['stats']['thresholds'] as $t) {
            if (abs($t['threshold'] - ($threshold ?? $map['stats']['suggested'] ?? 3.3)) < 0.01) {
                return $t;
            }
        }
        return null;
    }
}
