<?php

/**
 * Costruisce i pacchetti di esportazione (ZIP) per un confronto: riprese
 * originali, immagini di risultato (allineata, overlay, heatmap, maschera)
 * e un report leggibile (HTML) + uno strutturato (JSON) con parametri,
 * statistiche, regioni rilevate e annotazioni.
 */
final class ExportBuilder
{
    public static function slug(string $s, string $fallback = 'ripresa'): string
    {
        $s = trim($s);
        if ($s === '') {
            return $fallback;
        }
        $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        $s = preg_replace('/[^A-Za-z0-9]+/', '_', $s);
        $s = trim($s, '_');
        return $s !== '' ? substr($s, 0, 60) : $fallback;
    }

    /**
     * Raccoglie tutto il necessario per esportare un confronto: elenco dei
     * file fisici da includere nello ZIP (con il nome che avranno al suo
     * interno) e i contenuti dei due report generati al volo.
     *
     * Ritorna null se il confronto non esiste più.
     *
     * @param bool $withSources con gli originali delle fonti (GeoTIFF importati,
     *   aree ruotate): nell'export della libreria si ripeterebbero a ogni confronto
     */
    public static function comparisonBundle(int $comparisonId, bool $withSources = true): ?array
    {
        $comparison = Comparison::find($comparisonId);
        if (!$comparison) {
            return null;
        }
        $comparison = ObjectChange::refresh($comparison);
        $study = Study::find((int) $comparison['study_id']);
        $captureA = Capture::find((int) $comparison['capture_a_id']);
        $captureB = Capture::find((int) $comparison['capture_b_id']);
        if (!$study || !$captureA || !$captureB) {
            return null;
        }

        $params = json_decode($comparison['params_json'], true) ?: [];
        $stats = json_decode($comparison['stats_json'], true) ?: [];
        $regions = json_decode($comparison['regions_json'], true) ?: [];
        $resultPaths = json_decode($comparison['result_paths_json'], true) ?: [];
        $registration = json_decode($comparison['registration_json'], true) ?: [];
        $objects = json_decode($comparison['objects_json'] ?? '', true) ?: null;
        $annotations = array_map(function ($a) {
            $a['coords'] = json_decode($a['coords_json'], true);
            return $a;
        }, Annotation::forComparison($comparisonId));

        $root = Config::storageRoot();
        $extA = self::extensionOf($captureA['relative_path']);
        $extB = self::extensionOf($captureB['relative_path']);
        $labelA = self::slug($captureA['label'] ?: ('capture_' . $captureA['id']), 'A');
        $labelB = self::slug($captureB['label'] ?: ('capture_' . $captureB['id']), 'B');

        $zipNames = [
            'capture_a' => "01_originale_A_{$labelA}.{$extA}",
            'capture_b' => "02_originale_B_{$labelB}.{$extB}",
            'aligned_b' => '03_risultato_allineato.jpg',
            'overlay' => '04_risultato_overlay.jpg',
            'heatmap' => '05_risultato_heatmap.jpg',
            'mask' => '06_risultato_maschera.png',
            'edges' => '07_risultato_contorni.jpg',
            'burn_change' => '10_bruciato.png',
            'vegetation_change' => '11_vegetazione.png',
            'water_change' => '12_acqua.png',
        ];

        $files = [];
        $add = function (string $key, string $sourceRelative) use (&$files, &$zipNames, $root) {
            $full = $root . '/' . $sourceRelative;
            if (is_file($full)) {
                $files[] = ['source' => $full, 'zip_name' => $zipNames[$key]];
            }
        };
        $add('capture_a', $captureA['relative_path']);
        $add('capture_b', $captureB['relative_path']);
        // L'originale della fonte, dove è diverso dall'immagine di lavoro.
        foreach ($withSources ? ['a' => $captureA, 'b' => $captureB] : [] as $k => $c) {
            $original = Custody::filesOf($c)['original'] ?? null;
            if ($original && (int) @filesize($root . '/' . $original) <= self::MAX_SOURCE_BYTES) {
                $zipNames["source_$k"] = ($k === 'a' ? '08_fonte_A.' : '09_fonte_B.') . self::extensionOf($original);
                $add("source_$k", $original);
            }
        }
        if (!empty($resultPaths['aligned_b'])) $add('aligned_b', $resultPaths['aligned_b']);
        if (!empty($resultPaths['overlay'])) $add('overlay', $resultPaths['overlay']);
        if (!empty($resultPaths['heatmap'])) $add('heatmap', $resultPaths['heatmap']);
        if (!empty($resultPaths['mask'])) $add('mask', $resultPaths['mask']);
        if (!empty($resultPaths['edges'])) $add('edges', $resultPaths['edges']);
        foreach (array_keys(IndexChange::VIEWS) as $view) {
            if (!empty($resultPaths[$view])) $add($view, $resultPaths[$view]);
        }

        $data = [
            'study' => $study,
            'capture_a' => $captureA,
            'capture_b' => $captureB,
            'comparison' => $comparison,
            'params' => $params,
            'stats' => $stats,
            'regions' => $regions,
            'registration' => $registration,
            'objects' => $objects,
            'annotations' => $annotations,
            'sheet_a' => Custody::sheet($captureA),
            'sheet_b' => Custody::sheet($captureB),
        ];
        // Impronte dei file nel pacchetto, calcolate adesso su ciò che vi entra.
        foreach ($files as &$f) {
            $f['sha256'] = (string) hash_file('sha256', $f['source']);
        }
        unset($f);
        // Prima il registro, poi il sigillo: così il report contiene la riga
        // della propria esportazione.
        $what = 'pacchetto del confronto #' . $comparisonId;
        Custody::recordExport($captureA, $what, null, null);
        Custody::recordExport($captureB, $what, null, null);
        $data['package'] = array_map(fn($f) => ['name' => $f['zip_name'], 'sha256' => $f['sha256']], $files);
        $data['seal'] = Custody::seal();

        // Tutto ciò che si genera al volo, con il nome che avrà nello ZIP.
        $texts = ['report.html' => self::reportHtml($data, $zipNames), 'report.json' => self::reportJson($data)];
        if ($gis = GisExport::forComparison($comparison)) {
            $texts += ['livelli.kml' => GisExport::kml($gis), 'livelli.geojson' => GisExport::geoJson($gis)];
        }
        $sums = '';
        foreach ($data['package'] as $f) {
            $sums .= $f['sha256'] . '  ' . $f['name'] . "\n";
        }
        foreach ($texts as $name => $text) {
            $sums .= hash('sha256', $text) . "  $name\n";
        }
        // Si controlla con: sha256sum -c SHA256SUMS.txt
        $texts['SHA256SUMS.txt'] = $sums;

        return [
            'folder_name' => self::slug($study['title']) . '_' . self::slug($comparison['title'] ?: ('confronto_' . $comparisonId)),
            'files' => $files,
            'texts' => $texts,
        ];
    }

    /**
     * Aggiunge un file senza comprimerlo: sono immagini già compresse, e
     * ripassarle costava secondi per ogni confronto senza guadagnare spazio.
     */
    public static function addFile(ZipArchive $zip, string $source, string $name): void
    {
        $zip->addFile($source, $name);
        $zip->setCompressionName($name, ZipArchive::CM_STORE);
    }

    /**
     * Chiude lo ZIP, lo invia e lo elimina. close() è il momento in cui il
     * file si scrive davvero: con il disco dei temporanei pieno fallisce, e
     * senza controllo partiva un pacchetto vuoto con esito positivo.
     */
    public static function sendZip(ZipArchive $zip, string $path, string $filename): never
    {
        $ok = @$zip->close();
        clearstatcache(true, $path);
        if (!$ok || !@filesize($path)) {
            @unlink($path);
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            exit('Pacchetto non creato: controlla lo spazio libero sul disco dei file temporanei.');
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private');
        // Tolto dal disco prima di mandarlo (il file aperto resta leggibile): se
        // il browser chiude a metà PHP si ferma qui, e lo ZIP restava per sempre.
        $zip = fopen($path, 'rb');
        unlink($path);
        fpassthru($zip);
        exit;
    }

    /** Oltre questa misura la fonte non entra nello ZIP: si scarica dalla ripresa. */
    private const MAX_SOURCE_BYTES = 209715200;

    /** Riquadro HTML di una ripresa: provenienza, area, impronte dei file. */
    private static function sheetHtml(array $s, string $role): string
    {
        $e = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $corner = fn(array $c) => sprintf('%.6F, %.6F', $c[1], $c[0]);
        $acquired = $s['acquired'] ?: ($s['capture_date'] ? format_date_it($s['capture_date']) : null);
        if ($s['acquired_utc']) {
            $acquired .= ' (' . gmdate('d/m/Y H:i:s', (int) strtotime($s['acquired_utc'])) . ' UTC)';
        }
        $rows = array_filter([
            'Ruolo' => $role,
            'Etichetta' => $s['label'] ?: '—',
            'Fonte' => $s['source'],
            'Sensore' => $s['sensor'],
            'Risoluzione del sensore' => $s['sensor_resolution_m'] ? str_replace('.', ',', (string) $s['sensor_resolution_m']) . ' m' : null,
            'Acquisita' => $acquired ?: 'data non nota',
            'Orbita' => $s['orbit'],
            'Nuvole' => $s['cloud'],
            'Scaricata' => $s['fetched_at'] ? date('d/m/Y H:i:s T', (int) strtotime($s['fetched_at'])) : null,
            'Attribuzione' => $s['attribution'],
            'Copia della ripresa' => $s['derived_from'] ? '#' . $s['derived_from'] : null,
            'Dimensioni' => $s['width'] . '×' . $s['height'] . ' px' . ($s['pixel_size_m'] ? ' (' . str_replace('.', ',', (string) $s['pixel_size_m']) . ' m/pixel)' : ''),
            'Rotazione' => $s['rotation'] ? str_replace('.', ',', (string) round($s['rotation'], 2)) . '°' : null,
        ], fn($v) => $v !== null && $v !== '');
        $html = '';
        foreach ($rows as $k => $v) {
            $html .= '<div class="kv"><span>' . $e($k) . '</span><span>' . $e($v) . '</span></div>';
        }
        if ($s['corners_lon_lat']) {
            foreach (['Alto sinistra', 'Alto destra', 'Basso destra', 'Basso sinistra'] as $i => $name) {
                $html .= '<div class="kv"><span>' . $name . ' (lat, lon)</span><span>' . $corner($s['corners_lon_lat'][$i]) . '</span></div>';
            }
        } else {
            $html .= '<div class="kv"><span>Area</span><span>coordinate non note</span></div>';
        }
        foreach ($s['files'] as $f) {
            $html .= '<div class="hash"><span>SHA-256 · ' . $e(Custody::ROLES[$f['role']] ?? $f['role']) . ' · registrata '
                . ($f['at_creation'] ? 'al salvataggio' : 'dopo il salvataggio') . ', ' . $e(format_datetime_it(rtrim($f['recorded_at'], 'Z'))) . '</span>' . $e($f['sha256']) . '</div>';
        }
        return '<div class="panel">' . $html . '</div>';
    }

    private static function extensionOf(string $relativePath): string
    {
        $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        return $ext !== '' ? $ext : 'jpg';
    }

    private static function reportJson(array $d): string
    {
        return json_encode([
            'generated_at' => date('c'),
            'files' => $d['package'],
            'custody_seal' => $d['seal'] ? ['entry' => $d['seal']['id'], 'sha256' => $d['seal']['hash'], 'at' => $d['seal']['at'] . 'Z'] : null,
            'study' => [
                'title' => $d['study']['title'],
                'area_name' => $d['study']['area_name'],
                'notes' => $d['study']['notes'],
                'bbox' => $d['study']['bbox_json'] ? json_decode($d['study']['bbox_json'], true) : null,
            ],
            'capture_a' => $d['sheet_a'],
            'capture_b' => $d['sheet_b'],
            'comparison' => [
                'id' => (int) $d['comparison']['id'],
                'title' => $d['comparison']['title'],
                'created_at' => $d['comparison']['created_at'],
                'saved_to_library' => (bool) $d['comparison']['is_saved_to_library'],
            ],
            'params' => $d['params'],
            'registration' => $d['registration'],
            'objects' => $d['objects'],
            'stats' => $d['stats'],
            'regions' => $d['regions'],
            'annotations' => array_map(fn($a) => [
                'label' => $a['label'],
                'notes' => $a['notes'],
                'target_image' => $a['target_image'],
                'coords' => $a['coords'],
                'color' => $a['color'],
                'created_at' => $a['created_at'],
            ], $d['annotations']),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function reportHtml(array $d, array $zipNames): string
    {
        $e = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $study = $d['study']; $capA = $d['capture_a']; $capB = $d['capture_b']; $cmp = $d['comparison'];
        $stats = $d['stats']; $params = $d['params']; $regions = $d['regions']; $reg = $d['registration'];
        $annotations = $d['annotations'];
        $method = (string) ($params['diff_method'] ?? '');
        $diffMethodLabel = ComparisonRunner::DIFF_METHODS[$method] ?? ($method ?: '—');
        if ($method === 'robust' && !empty($params['analysis_scale_m'])) {
            $diffMethodLabel = 'Robusto: oggetti e colori a ' . str_replace('.', ',', (string) $params['analysis_scale_m']) . ' m';
        }
        if (($params['diff_method_requested'] ?? '') === 'auto') {
            $diffMethodLabel .= ' (scelto automaticamente)';
        }

        // Confronto per oggetti (vedi ObjectChange): riepilogo ed elenco dei
        // cambiamenti; i rimasti solo nel conteggio.
        $objectsHtml = '';
        $objects = $d['objects'] ?? null;
        if ($objects && empty($objects['available'])) {
            $objectsHtml = '<h2>Oggetti comparsi e spariti</h2><div class="panel muted">Non disponibile: ' . $e($objects['reason'] ?? '') . '</div>';
        } elseif ($objects) {
            $statusLabels = ['appeared' => 'Comparso', 'disappeared' => 'Sparito', 'unchanged' => 'Rimasto'];
            $rows = '';
            foreach ($objects['objects'] ?? [] as $o) {
                if ($o['status'] === 'unchanged') {
                    continue;
                }
                $size = !empty($o['size_m']) ? str_replace('.', ',', $o['size_m'][0] . '×' . $o['size_m'][1]) . ' m' : '—';
                $rows .= '<tr><td>' . (int) $o['n'] . '</td><td>' . $e($statusLabels[$o['status']] ?? $o['status']) . '</td><td>' . $e($o['label'])
                    . '</td><td>' . $e($size) . '</td><td>' . $e(ObjectChange::typeText($o)) . '</td></tr>';
            }
            if ($rows === '') {
                $rows = '<tr><td colspan="5" class="muted">Nessun oggetto comparso o sparito.</td></tr>';
            }
            $objectsHtml = '<h2>Oggetti comparsi e spariti</h2><div class="panel"><p>' . $e(ucfirst($objects['summary'] ?? '')) . '.</p>'
                . '<p class="muted">' . (!empty($objects['verified']) ? 'Oggetti verificati dall\'analista su entrambe le riprese' : 'Rilevamento automatico su entrambe le riprese') . ' (confidenza minima ' . $e(round(($objects['confidence'] ?? 0) * 100)) . '%), '
                . 'oggetti abbinati per posizione, categoria e dimensioni: "rimasto" vuol dire stesso posto e misure compatibili, non per forza lo stesso esemplare. I riquadri includono margine e ombra: le dimensioni sono un limite superiore. I tipi compatibili vengono dalle sole misure, che tipi molto diversi possono avere quasi uguali. ' . $e(implode(' ', $objects['notes'] ?? [])) . '</p>'
                . '<table><thead><tr><th>#</th><th>Stato</th><th>Oggetto</th><th>Dimensioni</th><th>Tipo confermato, o compatibili per misure</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $regionsRows = '';
        foreach ($regions as $i => $r) {
            $regionsRows .= '<tr><td>#' . ($i + 1) . '</td><td>' . (int)$r['x'] . ', ' . (int)$r['y'] . '</td><td>' . (int)$r['w'] . '&times;' . (int)$r['h'] . ' px</td><td>' . (int)$r['area'] . ' px&sup2;</td></tr>';
        }
        if (!$regions) {
            $regionsRows = '<tr><td colspan="4" class="muted">Nessuna regione di cambiamento rilevata con i parametri usati.</td></tr>';
        }

        $annotationRows = '';
        foreach ($annotations as $a) {
            $annotationRows .= '<tr><td>' . $e($a['label'] ?: '—') . '</td><td>' . $e($a['notes'] ?: '—') . '</td><td>' . $e($a['target_image']) . '</td></tr>';
        }
        if (!$annotations) {
            $annotationRows = '<tr><td colspan="3" class="muted">Nessuna annotazione manuale su questo confronto.</td></tr>';
        }

        $bboxLine = '';
        if (!empty($study['bbox_json'])) {
            $bbox = json_decode($study['bbox_json'], true);
            if (is_array($bbox) && count($bbox) === 4) {
                $bboxLine = '<div class="kv"><span>Bounding box</span><span>' . implode(', ', array_map(fn($v) => round((float)$v, 5), $bbox)) . '</span></div>';
            }
        }

        $sheetA = self::sheetHtml($d['sheet_a'], 'A · PRIMA');
        $sheetB = self::sheetHtml($d['sheet_b'], 'B · DOPO');
        $packageRows = '';
        foreach ($d['package'] as $f) {
            $packageRows .= '<tr><td>' . $e($f['name']) . '</td><td class="mono">' . $e($f['sha256']) . '</td></tr>';
        }
        $sealLine = $d['seal'] ? 'Sigillo del registro di custodia: riga ' . (int) $d['seal']['id'] . ', ' . $e($d['seal']['hash']) . '.' : '';

        $title = $e($cmp['title'] ?: ('Confronto #' . $cmp['id']));
        $changedPct = isset($stats['changed_ratio']) ? round($stats['changed_ratio'] * 100, 2) . '%' : '—';

        // Tutte le immagini del report sono nella griglia della ripresa A.
        $imgStyle = ($css = Capture::displayStyle($capA)) !== '' ? ' style="' . $e($css) . '"' : '';

        $indicesHtml = '';
        if ($indexRows = IndexChange::rows($stats['indices'] ?? null)) {
            $indicesHtml = '<h2>Bruciato, vegetazione, acqua</h2><div class="panel">'
                . implode('', array_map(fn($r) => '<div class="kv"><span>' . $e($r[0]) . '</span><span>' . $e($r[1]) . '</span></div>', $indexRows))
                . '<p class="muted">Misure dalle bande Sentinel-2 (soglie di Key e Benson per il bruciato), senza verifica sul terreno: raccolti, arature e siccità possono dare lo stesso segnale.</p></div><div class="imgs">';
            foreach (IndexChange::VIEWS as $view => $caption) {
                if (in_array($zipNames[$view], array_column($d['package'], 'name'), true)) {
                    $indicesHtml .= "<figure><img{$imgStyle} src=\"{$zipNames[$view]}\" alt=\"\"><figcaption>{$e(ucfirst($caption))}</figcaption></figure>";
                }
            }
            $indicesHtml .= '</div>';
        }

        return <<<HTML
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<title>OrbitalEye — {$title}</title>
<style>
  :root {
    --bg: #060a10; --panel: #0b131c; --line: #1c2e3d; --cyan: #00fff2;
    --text: #d9f6f5; --muted: #7fa3ab; --amber: #ffb020;
  }
  * { box-sizing: border-box; }
  body { background: var(--bg); color: var(--text); font-family: 'Courier New', monospace; margin: 0; padding: 32px; line-height: 1.5; }
  h1 { color: var(--cyan); font-size: 22px; letter-spacing: 0.06em; text-transform: uppercase; margin: 0 0 4px 0; }
  h2 { color: var(--cyan); font-size: 14px; letter-spacing: 0.06em; text-transform: uppercase; border-bottom: 1px solid var(--line); padding-bottom: 6px; margin-top: 36px; }
  .sub { color: var(--muted); font-size: 12px; letter-spacing: 0.1em; text-transform: uppercase; margin-bottom: 28px; }
  .panel { background: var(--panel); border: 1px solid var(--line); border-radius: 4px; padding: 18px 22px; margin-bottom: 18px; }
  .kv { display: flex; justify-content: space-between; gap: 20px; padding: 4px 0; font-size: 13px; border-bottom: 1px dashed var(--line); }
  .kv:last-child { border-bottom: none; }
  .kv span:first-child { color: var(--muted); }
  .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid var(--line); }
  th { color: var(--muted); text-transform: uppercase; font-size: 10px; letter-spacing: 0.05em; }
  .muted { color: var(--muted); font-style: italic; }
  .hash, .mono { font-size: 11px; word-break: break-all; }
  .hash { padding-top: 8px; }
  .hash span { display: block; color: var(--muted); }
  .stat-row { display: flex; gap: 14px; flex-wrap: wrap; margin-bottom: 8px; }
  .stat { background: var(--panel); border: 1px solid var(--line); border-radius: 4px; padding: 14px 18px; min-width: 140px; }
  .stat .v { color: var(--cyan); font-size: 24px; font-weight: bold; }
  .stat .l { color: var(--muted); font-size: 11px; text-transform: uppercase; margin-top: 4px; }
  .imgs { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 10px; }
  .imgs figure { margin: 0; background: #000; border: 1px solid var(--line); border-radius: 4px; overflow: hidden; }
  .imgs img { width: 100%; display: block; }
  .imgs figcaption { padding: 6px 10px; font-size: 11px; color: var(--muted); text-transform: uppercase; letter-spacing: 0.05em; }
  footer { margin-top: 40px; color: var(--muted); font-size: 11px; text-align: center; letter-spacing: 0.05em; }
  @media print {
    body { background: #fff; color: #111; }
    .panel, .stat, .imgs figure { background: #f4f4f4; border-color: #ccc; }
    h1, h2, .stat .v { color: #005f5a; }
  }
</style>
</head>
<body>
  <h1>&#9670; ORBITALEYE — Report di analisi comparativa</h1>
  <div class="sub">Generato il {$e(date('d/m/Y H:i'))} · Confronto #{$e($cmp['id'])}</div>

  <div class="panel">
    <div class="kv"><span>Studio</span><span>{$e($study['title'])}</span></div>
    <div class="kv"><span>Area</span><span>{$e($study['area_name'] ?: '—')}</span></div>
    <div class="kv"><span>Titolo confronto</span><span>{$title}</span></div>
    <div class="kv"><span>Eseguito il</span><span>{$e(format_datetime_it($cmp['created_at']))}</span></div>
    {$bboxLine}
  </div>

  <h2>Riprese analizzate</h2>
  <div class="grid2">
    {$sheetA}
    {$sheetB}
  </div>

  <h2>Parametri di analisi</h2>
  <div class="panel">
    <div class="kv"><span>Metodo diff</span><span>{$e($diffMethodLabel)}</span></div>
    <div class="kv"><span>Soglia</span><span>{$e($params['use_otsu'] ?? false ? 'Automatica (Otsu)' : ($params['threshold'] ?? '—'))}</span></div>
    <div class="kv"><span>Limitato alla zona</span><span>{$e($params['zone_name'] ?? 'no, tutta l\'area comune')}</span></div>
    <div class="kv"><span>Area minima blob</span><span>{$e($params['min_blob_area'] ?? '—')} px&sup2;</span></div>
    <div class="kv"><span>Kernel morfologico</span><span>{$e($params['morph_kernel'] ?? '—')}</span></div>
    <div class="kv"><span>Allineamento automatico</span><span>{$e(!empty($params['align']) ? 'Sì' : 'No')}</span></div>
    <div class="kv"><span>Metodo di registrazione</span><span>{$e($reg['method'] ?? '—')} (confidenza {$e(isset($reg['confidence']) ? round($reg['confidence'] * 100) . '%' : '—')}){$e(Comparison::alignmentDoubtful($reg) ? ' — incerto: verificare a vista che strade ed edifici coincidano' : '')}</span></div>
  </div>

  <h2>Risultati</h2>
  <div class="stat-row">
    <div class="stat"><div class="v">{$e($changedPct)}</div><div class="l">Superficie variata</div></div>
    <div class="stat"><div class="v">{$e($stats['num_regions'] ?? 0)}</div><div class="l">Regioni rilevate</div></div>
    <div class="stat"><div class="v">{$e($stats['largest_region_area'] ?? 0)}</div><div class="l">Area regione max (px&sup2;)</div></div>
    <div class="stat"><div class="v">{$e($stats['changed_pixels'] ?? 0)}</div><div class="l">Pixel variati</div></div>
  </div>

  <div class="imgs">
    <figure><img{$imgStyle} src="{$zipNames['overlay']}" alt="Overlay"><figcaption>Overlay differenze</figcaption></figure>
    <figure><img{$imgStyle} src="{$zipNames['heatmap']}" alt="Heatmap"><figcaption>Heatmap</figcaption></figure>
    <figure><img{$imgStyle} src="{$zipNames['capture_a']}" alt="Prima"><figcaption>Originale A — prima</figcaption></figure>
    <figure><img{$imgStyle} src="{$zipNames['aligned_b']}" alt="Dopo (allineata)"><figcaption>Originale B — dopo (allineata su A)</figcaption></figure>
  </div>

  {$indicesHtml}

  {$objectsHtml}

  <h2>Regioni di cambiamento rilevate</h2>
  <div class="panel">
    <table>
      <thead><tr><th>#</th><th>Posizione (x, y)</th><th>Dimensione</th><th>Area</th></tr></thead>
      <tbody>{$regionsRows}</tbody>
    </table>
  </div>

  <h2>Annotazioni operatore</h2>
  <div class="panel">
    <table>
      <thead><tr><th>Etichetta</th><th>Note</th><th>Vista</th></tr></thead>
      <tbody>{$annotationRows}</tbody>
    </table>
  </div>

  <h2>Integrità del pacchetto</h2>
  <div class="panel">
    <p class="muted">Impronte SHA-256 dei file allegati, da controllare con <code>sha256sum -c SHA256SUMS.txt</code>. {$sealLine}</p>
    <table>
      <thead><tr><th>File</th><th>SHA-256</th></tr></thead>
      <tbody>{$packageRows}</tbody>
    </table>
  </div>

  <footer>ORBITALEYE // ANALISI COMPARATIVA IMMAGINI SATELLITARI // AD USO LOCALE — report generato automaticamente, dati completi in report.json</footer>
</body>
</html>
HTML;
    }
}
