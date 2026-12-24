<?php

/**
 * Cronologia di uno studio: in un solo elenco, per data di ciò che è successo a
 * terra (non di quando lo si è scaricato), le riprese, i cambiamenti fra l'una e
 * l'altra, le anomalie delle serie, i danni, i punti di calore, gli aerei e le
 * navi. Due fonti indipendenti che dicono la stessa cosa negli stessi giorni
 * valgono più di una: qui si vedono accanto.
 */
final class StudyTimeline
{
    /** Tipo => [nome, simbolo] */
    public const KINDS = [
        'capture' => ['Riprese', '📷'],
        'change' => ['Confronti', '⇄'],
        'series' => ['Anomalie Sentinel', '📈'],
        'damage' => ['Danni dal radar', '💥'],
        'hotspot' => ['Punti di calore', '🔥'],
        'aircraft' => ['Aerei', '✈'],
        'ship' => ['Navi', '🚢'],
    ];

    /**
     * @param string[] $kinds tipi voluti, vuoto = tutti
     * @return array<int,array{date:string, time:?string, until:?string, kind:string, title:string, detail:string, link:string}> dal più recente
     */
    public static function forStudy(int $studyId, ?string $from = null, ?string $to = null, array $kinds = []): array
    {
        $out = [];
        foreach ($kinds ?: array_keys(self::KINDS) as $kind) {
            if (isset(self::KINDS[$kind])) {
                array_push($out, ...array_map(fn($e) => $e + ['kind' => $kind, 'time' => null, 'until' => null, 'detail' => ''], self::{'read' . ucfirst($kind)}($studyId, $from, $to)));
            }
        }
        $out = array_values(array_filter($out, fn($e) => (!$from || ($e['until'] ?? $e['date']) >= $from) && (!$to || $e['date'] <= $to)));
        $order = array_flip(array_keys(self::KINDS));
        usort($out, fn($a, $b) => [$b['date'], $b['time'] ?? '', $order[$a['kind']]] <=> [$a['date'], $a['time'] ?? '', $order[$b['kind']]]);
        return $out;
    }

    /** Data reale dell'immagine e, se non è nota, quella indicata a mano. */
    private static function dateOf(array $capture): ?string
    {
        return ImageryAttribution::forCapture($capture)['date'] ?: ($capture['capture_date'] ?: null);
    }

    private static function readCapture(int $studyId): array
    {
        $out = [];
        foreach (AreaHistory::forStudy($studyId) as $r) {
            if (!$r['date']) {
                continue;
            }
            $counts = [];
            foreach (array_filter($r['counts'] ?? []) as $class => $n) {
                $counts[] = "$n " . (($n === 1 ? DetectionReview::CLASSES : Detection::HISTORY_CLASSES)[$class] ?? $class);
            }
            $types = array_map(fn($t, $n) => $n > 1 ? "$t ×$n" : $t, array_keys($r['types']), $r['types']);
            $out[] = ['date' => $r['date'], 'title' => $r['label'], 'link' => 'analyze_capture.php?id=' . $r['capture_id'],
                'detail' => implode('. ', array_filter([$r['source'], $counts ? 'Rilevati: ' . implode(', ', $counts) : '', $types ? 'Tipi: ' . implode(', ', $types) : '']))];
        }
        return $out;
    }

    private static function readChange(int $studyId): array
    {
        $out = [];
        foreach (Comparison::forStudy($studyId) as $c) {
            $dates = array_map(fn($k) => ($x = Capture::find((int) $c[$k])) ? self::dateOf($x) : null, ['capture_a_id', 'capture_b_id']);
            if (!$dates[0] || !$dates[1]) {
                continue;
            }
            $stats = json_decode($c['stats_json'] ?? '', true) ?: [];
            $objects = json_decode($c['objects_json'] ?? '', true) ?: [];
            $zone = json_decode($c['params_json'] ?? '', true)['zone_name'] ?? null;
            $out[] = ['date' => max($dates), 'title' => $c['title'] ?: 'Confronto con il ' . format_date_it(min($dates)), 'link' => "study.php?id=$studyId&comparison=" . $c['id'],
                'detail' => implode('. ', array_filter([
                    isset($stats['changed_ratio']) ? 'Superficie cambiata: ' . str_replace('.', ',', (string) round($stats['changed_ratio'] * 100, 1)) . '%' . ($zone ? " della zona $zone" : '') : '',
                    !empty($objects['available']) ? ucfirst((string) ($objects['summary'] ?? '')) : '',
                ]))];
        }
        return $out;
    }

    private static function readSeries(int $studyId): array
    {
        $out = [];
        foreach (AreaSeries::forStudy($studyId) as $s) {
            foreach (AreaSeries::analyse($s)['events'] as $e) {
                $out[] = ['date' => $e['from'], 'until' => $e['to'], 'title' => $s['name'], 'detail' => $e['text'] . ($e['orbit'] ? " (orbita {$e['orbit']})" : ''), 'link' => "sentinel.php?id=$studyId&series=" . $s['id']];
            }
        }
        return $out;
    }

    private static function readDamage(int $studyId): array
    {
        $out = [];
        foreach (DamageMap::forStudy($studyId) as $m) {
            $t = DamageMap::atThreshold($m);
            $out[] = ['date' => $m['event_date'], 'title' => $m['title'], 'link' => "sentinel.php?id=$studyId",
                'detail' => $t ? self::area((float) $t['area_m2']) . ' con l\'eco radar cambiata (' . str_replace('.', ',', (string) round($t['share'] * 100, 1)) . '%'
                    . (isset($t['control_share']) ? '; prima dell\'evento ' . str_replace('.', ',', (string) round($t['control_share'] * 100, 1)) . '%' : '') . ')' : ''];
        }
        return $out;
    }

    private static function readHotspot(int $studyId, ?string $from, ?string $to): array
    {
        return array_map(fn($d) => ['date' => $d['date'], 'title' => $d['count'] === 1 ? 'Un punto di calore' : $d['count'] . ' punti di calore', 'link' => "sources.php?id=$studyId#calore",
            'detail' => 'Potenza massima ' . str_replace('.', ',', (string) round($d['frp_mw'], 1)) . ' MW' . ($d['night'] ? ', ' . ($d['night'] === $d['count'] ? 'di notte' : $d['night'] . ' di notte') : '')], Hotspots::days($studyId, $from, $to));
    }

    private static function readAircraft(int $studyId, ?string $from, ?string $to): array
    {
        return array_map(fn($d) => ['date' => $d['date'], 'title' => $d['total'] === 1 ? 'Un velivolo' : $d['total'] . ' velivoli', 'link' => "sources.php?id=$studyId#aerei",
            'detail' => implode(', ', array_filter([
                $d['military'] ? $d['military'] . ' militar' . ($d['military'] === 1 ? 'e' : 'i') . ' (' . implode(', ', array_map(fn($t, $n) => $n > 1 ? "$t ×$n" : $t, array_keys($d['types']), $d['types'])) . ')' : '',
                $d['ground'] ? $d['ground'] . ' a terra' : '']))], AircraftLog::days($studyId, $from, $to));
    }

    private static function readShip(int $studyId): array
    {
        return array_map(fn($s) => ['date' => substr($s['pass_at'], 0, 10), 'time' => substr($s['pass_at'], 11, 5), 'title' => ucfirst(ShipScan::summary($s)), 'link' => "sources.php?id=$studyId&scan={$s['id']}#navi",
            'detail' => 'Radar Sentinel-1, ' . $s['area_name']], ShipScan::forStudy($studyId));
    }

    private static function area(float $m2): string
    {
        return $m2 >= 1e6 ? number_format($m2 / 1e6, 2, ',', '.') . ' km²' : ($m2 >= 1e4 ? number_format($m2 / 1e4, 1, ',', '.') . ' ha' : number_format($m2, 0, ',', '.') . ' m²');
    }

    public static function csv(array $events): string
    {
        return Csv::make(['data', 'ora_utc', 'fino_al', 'tipo', 'evento', 'dettaglio'],
            array_map(fn($e) => [$e['date'], $e['time'], $e['until'], self::KINDS[$e['kind']][0], $e['title'], $e['detail']], $events));
    }
}
