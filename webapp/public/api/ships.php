<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Navi dal radar Sentinel-1 (vedi ShipScan).
 *  GET ?id=N[&format=csv|kml|geojson]   una ricerca, o i suoi file
 *  POST {study_id, area, margin_m}      passaggi disponibili e costo previsto
 *  DELETE {id}
 * La ricerca è un lavoro in background (api/jobs.php, "ships").
 */
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST') {
    $body = json_body();
    $study = Study::find((int) ($body['study_id'] ?? 0));
    if (!$study) {
        respond_json(['error' => 'Studio non trovato'], 404);
    }
    session_write_close();
    try {
        respond_json(['plan' => ShipScan::plan($study, $body)]);
    } catch (InvalidArgumentException $e) {
        respond_json(['error' => $e->getMessage()], 400);
    } catch (PythonServiceException $e) {
        respond_json(['error' => $e->getMessage()], 502);
    }
}
$scan = ShipScan::find((int) ($method === 'GET' ? ($_GET['id'] ?? 0) : (json_body()['id'] ?? 0)));
if (!$scan) {
    respond_json(['error' => 'Ricerca non trovata'], 404);
}
if ($method === 'DELETE') {
    ShipScan::delete($scan['id']);
    respond_json(['ok' => true]);
}
if ($method !== 'GET') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
$format = (string) ($_GET['format'] ?? '');
$name = 'orbitaleye_navi_' . $scan['id'] . '_' . substr($scan['pass_at'], 0, 10);
if ($format === 'csv') {
    Csv::send(ShipScan::csv($scan), "$name.csv");
}
if ($format === 'kml' || $format === 'geojson') {
    GisExport::send(GisExport::forShips($scan), $format, $name);
}
respond_json(['scan' => array_diff_key($scan, ['paths' => 1]) + ['summary' => ShipScan::summary($scan), 'radar_url' => storage_url($scan['paths']['radar'])]]);
