<?php

/**
 * Storico di un'area: per ogni ripresa di uno studio, nell'ordine della data
 * REALE dell'immagine (non del download, vedi ImageryAttribution), quanti
 * aerei, elicotteri, navi e veicoli ha trovato il rilevamento automatico,
 * corretto con le verifiche dell'analista (VerifiedObjects), e quali tipi di
 * velivolo sono stati identificati: nelle annotazioni (etichette che
 * corrispondono a un tipo della tabella, vedi AircraftCatalog) o confermando
 * un oggetto.
 *
 * Usato dal pannello "Storico dell'area" (study.php) e dal suo export CSV
 * (api/area_history.php).
 */
final class AreaHistory
{
    public static function forStudy(int $studyId): array
    {
        $detections = Detection::forStudy($studyId);

        $typesByCapture = [];
        foreach (Annotation::forStudy($studyId) as $a) {
            if (($a['shape_type'] ?? '') === 'measure' || empty($a['capture_id'])) {
                continue;
            }
            $type = AircraftCatalog::typeForLabel($a['label'] ?? '');
            if ($type !== null) {
                $typesByCapture[(int) $a['capture_id']][$type] = ($typesByCapture[(int) $a['capture_id']][$type] ?? 0) + 1;
            }
        }

        $reviewsByCapture = DetectionReview::all($studyId);

        $zones = StudyZone::forStudy($studyId);
        $rows = [];
        foreach (Capture::forStudy($studyId) as $c) {
            $id = (int) $c['id'];
            $info = ImageryAttribution::forCapture($c);
            $mpp = Detection::resolveMpp($c);
            $mppMean = $mpp ? ($mpp['mpp_x'] + $mpp['mpp_y']) / 2 : null;
            $det = isset($detections[$id]) ? VerifiedObjects::forCapture($c, $detections[$id]) : null;
            // Lo stesso velivolo può essere sia annotato sia confermato: per
            // ogni tipo vale il numero maggiore, non la somma.
            $types = $typesByCapture[$id] ?? [];
            foreach (VerifiedObjects::types($reviewsByCapture[$id] ?? []) as $type => $n) {
                $types[$type] = max($types[$type] ?? 0, $n);
            }
            arsort($types);
            $rows[] = [
                'capture_id' => $id,
                'label' => $c['label'] ?: ('Ripresa #' . $id),
                'date' => $info['date'] ?: ($c['capture_date'] ?: null),
                'source' => Capture::sourceLabel($c),
                'mpp' => $mppMean !== null ? round($mppMean, 2) : null,
                'detectable' => (Detection::resolution($c) ?? 0.0) <= Detection::MAX_MPP,
                'detected_at' => $det['created_at'] ?? null,
                'confidence' => $det ? (float) $det['confidence'] : null,
                'counts' => $det ? array_map(fn($k) => (int) ($det['counts'][$k] ?? 0), array_combine(array_keys(Detection::HISTORY_CLASSES), array_keys(Detection::HISTORY_CLASSES))) : null,
                // null se nessun oggetto è stato giudicato (VerifiedObjects::statusText).
                'verification' => $det ? VerifiedObjects::statusText($det['verification']) : null,
                'types' => $types,
                // Per zona di conteggio (StudyZone): conteggi e copertura.
                'zones' => $det && $zones ? StudyZone::count($zones, $c, $det) : null,
            ];
        }
        usort($rows, fn($a, $b) => [$a['date'] ?? '9999', $a['capture_id']] <=> [$b['date'] ?? '9999', $b['capture_id']]);
        return $rows;
    }

    /** CSV (separatore ";" e virgola decimale, per i fogli di calcolo italiani). */
    public static function csv(array $rows, array $zones = []): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel riconosce l'UTF-8
        // Celle che un foglio di calcolo interpreterebbe come formula
        // (etichette scritte dall'utente che iniziano con = + - @).
        $cell = fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v;
        // Per ogni zona: le stesse classi e la copertura della ripresa.
        $zoneHeads = [];
        foreach ($zones as $z) {
            foreach (Detection::HISTORY_CLASSES as $label) {
                $zoneHeads[] = $z['name'] . ': ' . $label;
            }
            $zoneHeads[] = $z['name'] . ': copertura';
        }
        $coverage = ['full' => 'intera', 'partial' => 'parziale', 'none' => 'fuori'];
        fputcsv($out, array_merge(['data_immagine', 'ripresa', 'fonte', 'm_per_pixel', 'rilevamento_del', 'confidenza_min'],
            array_values(Detection::HISTORY_CLASSES), ['verifica', 'tipi_identificati'], array_map($cell, $zoneHeads)), ';', '"', '');
        foreach ($rows as $r) {
            $types = implode(', ', array_map(fn($t, $n) => $n > 1 ? "$t ×$n" : $t, array_keys($r['types']), $r['types']));
            fputcsv($out, array_merge(
                [$r['date'] ?? '', $cell($r['label']), $cell($r['source']),
                    $r['mpp'] !== null ? str_replace('.', ',', (string) $r['mpp']) : '',
                    // SQLite registra in UTC: nel file l'ora locale, come nell'interfaccia.
                    $r['detected_at'] ? date('Y-m-d H:i', strtotime($r['detected_at'] . ' UTC')) : '', $r['confidence'] !== null ? str_replace('.', ',', (string) $r['confidence']) : ''],
                $r['counts'] !== null ? array_values($r['counts']) : array_fill(0, count(Detection::HISTORY_CLASSES), ''),
                [$r['counts'] !== null ? ($r['verification'] ?? 'da verificare') : '', $cell($types)],
                self::zoneCells($r['zones'] ?? null, $zones, $coverage)
            ), ';', '"', '');
        }
        rewind($out);
        return stream_get_contents($out);
    }

    private static function zoneCells(?array $byZone, array $zones, array $coverage): array
    {
        $cells = [];
        foreach ($zones as $z) {
            $zc = $byZone[$z['id']] ?? null;
            foreach (array_keys(Detection::HISTORY_CLASSES) as $k) {
                $cells[] = isset($zc['counts'][$k]) ? $zc['counts'][$k] : '';
            }
            $cells[] = $zc ? $coverage[$zc['coverage']] : '';
        }
        return $cells;
    }
}
