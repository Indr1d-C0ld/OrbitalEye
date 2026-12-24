<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Mappe dei danni dal radar (vedi DamageMap).
 *  GET ?id=N                                 una mappa
 *  GET ?id=N&format=kml|geojson&threshold=T  le zone oltre la soglia
 *  GET ?id=N&format=tif                      i valori T in GeoTIFF
 *  POST {study_id, area, event, …}           passaggi disponibili e costo previsto
 *  DELETE {id}
 * Il calcolo è un lavoro in background (api/jobs.php, "damage").
 */
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST') {
    $body = json_body();
    $study = Study::find((int) ($body['study_id'] ?? 0));
    if (!$study) {
        respond_json(['error' => 'Studio non trovato'], 404);
    }
    try {
        respond_json(['plan' => DamageMap::plan($study, $body)]);
    } catch (InvalidArgumentException $e) {
        respond_json(['error' => $e->getMessage()], 400);
    } catch (PythonServiceException $e) {
        respond_json(['error' => $e->getMessage()], 502);
    }
}

$map = DamageMap::find((int) ($method === 'GET' ? ($_GET['id'] ?? 0) : (json_body()['id'] ?? 0)));
if (!$map) {
    respond_json(['error' => 'Mappa non trovata'], 404);
}
if ($method === 'DELETE') {
    DamageMap::delete($map['id']);
    respond_json(['ok' => true]);
}
if ($method !== 'GET') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}

$format = (string) ($_GET['format'] ?? '');
$name = 'orbitaleye_danni_' . $map['id'] . '_' . $map['event_date'];
if ($format === 'tif') {
    $file = Config::storageRoot() . '/' . $map['paths']['geotiff'];
    if (!is_file($file)) {
        respond_json(['error' => 'File non trovato'], 404);
    }
    header('Content-Type: image/tiff; application=geotiff');
    header('Content-Disposition: attachment; filename="' . $name . '.tif"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}
if ($format === 'kml' || $format === 'geojson') {
    $export = GisExport::forDamage($map, isset($_GET['threshold']) ? (float) $_GET['threshold'] : null);
    if (!$export) {
        respond_json(['error' => 'Soglia non valida'], 400);
    }
    header('Content-Type: ' . ($format === 'geojson' ? 'application/geo+json' : 'application/vnd.google-earth.kml+xml'));
    header('Content-Disposition: attachment; filename="' . $name . '.' . $format . '"');
    echo $format === 'geojson' ? GisExport::geoJson($export) : GisExport::kml($export);
    exit;
}
respond_json(['map' => array_diff_key($map, ['paths' => 1]) + ['levels_url' => storage_url($map['paths']['levels'])]]);
