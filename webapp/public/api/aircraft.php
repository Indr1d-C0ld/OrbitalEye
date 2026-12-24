<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Aerei con transponder sopra l'area di uno studio (vedi AircraftLog).
 *  POST {study_id, area, margin_m}             chi c'è adesso (non si salva)
 *  GET ?study_id=N[&from=&to=][&military=1]    registro; con &format=csv in tabella
 *  DELETE {study_id}                           svuota il registro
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
    try {
        [$name, $bbox] = StudyArea::pick($study, (string) ($body['area'] ?? 'study'), max(0, min(AircraftLog::MAX_MARGIN_M, (float) ($body['margin_m'] ?? 0))));
        respond_json(AircraftLog::now($bbox) + ['bbox' => $bbox, 'area_name' => $name]);
    } catch (InvalidArgumentException $e) {
        respond_json(['error' => $e->getMessage()], 400);
    } catch (PythonServiceException $e) {
        respond_json(['error' => $e->getMessage()], 502);
    }
}
if ($method === 'DELETE') {
    AircraftLog::clear($id);
    respond_json(['ok' => true]);
}
if ($method !== 'GET') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
[$from, $to] = [iso_date($_GET['from'] ?? null), iso_date($_GET['to'] ?? null)];
$military = !empty($_GET['military']);
if (($_GET['format'] ?? '') === 'csv') {
    Csv::send(AircraftLog::csv(AircraftLog::rows($id, $from, $to, $military, 100000)), "orbitaleye_aerei_$id.csv");
}
$fields = ['date', 'hex', 'first_seen', 'last_seen', 'samples', 'callsign', 'registration', 'type', 'description', 'operator', 'military', 'ground', 'min_altitude_m'];
respond_json([
    'rows' => array_map(fn($r) => array_intersect_key($r, array_flip($fields)), AircraftLog::rows($id, $from, $to, $military, 300)),
    'total' => AircraftLog::count($id, $from, $to, $military),
    'any' => AircraftLog::count($id) > 0,
    'days' => AircraftLog::days($id, $from, $to),
    'regulars' => AircraftLog::regulars($id, $from ?? gmdate('Y-m-d', time() - 90 * 86400)),
    'watch' => SourceWatch::publicState($id, 'aircraft'),
]);
