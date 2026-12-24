<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Passaggi dei satelliti su un'area (vedi SatellitePasses).
 *  POST {study_id, area, days, start_day, groups}  elenco dei passaggi
 *  GET ?study_id=N&area=…                          i prossimi 10 giorni a dati gratuiti, come calendario
 */
$get = $_SERVER['REQUEST_METHOD'] === 'GET';
$p = $get ? ['study_id' => $_GET['study_id'] ?? 0, 'area' => (string) ($_GET['area'] ?? 'study'), 'days' => SatellitePasses::MAX_DAYS, 'groups' => ['free']] : json_body();
$study = Study::find((int) ($p['study_id'] ?? 0));
if (!$study) {
    respond_json(['error' => 'Studio non trovato'], 404);
}
session_write_close(); // il calcolo dura qualche secondo: le altre pagine non devono aspettare
try {
    $r = SatellitePasses::compute($study, $p);
} catch (InvalidArgumentException $e) {
    respond_json(['error' => $e->getMessage()], 400);
} catch (PythonServiceException $e) {
    respond_json(['error' => $e->getMessage()], 502);
}
if (!$get) {
    respond_json($r);
}
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="orbitaleye_passaggi_' . (int) $study['id'] . '.ics"');
echo SatellitePasses::ics($study, $r['passes']);
