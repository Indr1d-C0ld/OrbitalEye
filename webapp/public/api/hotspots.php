<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Punti di calore NASA FIRMS (vedi Hotspots).
 *  POST {study_id, area, margin_m, days | from, to}  legge e salva nello studio
 *  GET ?study_id=N[&from=&to=]                       quelli salvati, raccolti in luoghi
 *      &format=csv|kml|geojson                       gli stessi, da scaricare
 *  DELETE {study_id}                                 li toglie dallo studio
 */
$method = $_SERVER['REQUEST_METHOD'];
$body = $method === 'GET' ? $_GET : json_body();
$study = Study::find((int) ($body['study_id'] ?? 0));
if (!$study) {
    respond_json(['error' => 'Studio non trovato'], 404);
}
$id = (int) $study['id'];

if ($method === 'POST') {
    session_write_close();
    set_time_limit(330);
    try {
        $r = Hotspots::read($study, $body);
        respond_json(['found' => count($r['hotspots'])] + array_diff_key($r, ['hotspots' => 1]));
    } catch (InvalidArgumentException $e) {
        respond_json(['error' => $e->getMessage()], 400);
    } catch (PythonServiceException $e) {
        respond_json(['error' => AppSettings::redact($e->getMessage())], 502);
    }
}
if ($method === 'DELETE') {
    Hotspots::clear($id);
    respond_json(['ok' => true]);
}
if ($method !== 'GET') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
$points = Hotspots::stored($id, iso_date($_GET['from'] ?? null), iso_date($_GET['to'] ?? null));
$format = (string) ($_GET['format'] ?? '');
if ($format === 'csv') {
    Csv::send(Hotspots::csv($points), "orbitaleye_calore_$id.csv");
}
if ($format === 'kml' || $format === 'geojson') {
    GisExport::send(GisExport::forHotspots($study, $points), $format, "orbitaleye_calore_$id");
}
$places = Hotspots::places($points);
respond_json([
    'points' => array_map(fn($h) => [(float) $h['lon'], (float) $h['lat'], $h['time'], $h['satellite'], (float) $h['frp_mw'], $h['confidence'], (bool) $h['night']], array_slice($points, -2000)),
    'total' => count($points), 'places' => array_slice($places, 0, 100), 'places_total' => count($places), 'watch' => SourceWatch::publicState($id, 'hotspots'),
]);
