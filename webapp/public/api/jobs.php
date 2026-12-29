<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Lavori in background (vedi Job):
 *  POST {type, params}      avvia un lavoro ('fetch' | 'compare' | 'detect' |
 *                           'detail' | 'import_tiles' | 'import_geotiff' | 'series' |
 *                           'damage' | 'ships' | 'animation' | 'verify_custody'), con gli stessi
 *                           parametri delle API dirette (fetch_capture.php,
 *                           compare.php,
 *                           detect.php; per 'detail' vedi DetailFetcher, per 'series'
 *                           AreaSeries, per 'damage' DamageMap, per 'ships' ShipScan,
 *                           per 'animation' Animation)
 *                           Se lo stesso lavoro è già in corso rende quello, con existing: true
 *  POST {action: 'cancel', id}  ferma un lavoro in coda o in corso
 *  GET  ?id=N               stato, avanzamento, messaggio, risultato o errore
 *  GET  ?study_id=N         lavori ancora in corso di uno studio
 *  GET  ?recent=N           gli ultimi N lavori di tutti gli studi, anche finiti (7 giorni)
 */
$method = $_SERVER['REQUEST_METHOD'];

$public = ApiView::job(...);

if ($method === 'GET') {
    if (!empty($_GET['id'])) {
        $job = Job::find((int) $_GET['id']);
        if (!$job) {
            respond_json(['error' => 'Lavoro non trovato'], 404);
        }
        respond_json(['job' => $public($job)]);
    }
    if (!empty($_GET['recent'])) {
        respond_json(['jobs' => array_map($public, Job::recent((int) $_GET['recent']))]);
    }
    $studyId = (int) ($_GET['study_id'] ?? 0);
    if (!$studyId) {
        respond_json(['error' => 'study_id mancante'], 400);
    }
    respond_json(['jobs' => array_map($public, Job::activeForStudy($studyId))]);
}

if ($method !== 'POST') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
$body = json_body();
if (($body['action'] ?? '') === 'cancel') {
    $job = Job::find((int) ($body['id'] ?? 0));
    if (!$job) {
        respond_json(['error' => 'Lavoro non trovato'], 404);
    }
    if (!Job::cancel((int) $job['id'])) {
        respond_json(['error' => 'Questo lavoro non si può più annullare.', 'job' => $public(Job::find((int) $job['id']))], 409);
    }
    respond_json(['job' => $public(Job::find((int) $job['id']))]);
}
$type = is_string($body['type'] ?? null) ? $body['type'] : '';
$params = is_array($body['params'] ?? null) ? $body['params'] : [];
if (!in_array($type, Job::types(), true)) {
    respond_json(['error' => 'Tipo di lavoro non valido'], 400);
}
// Lo studio del lavoro: dai parametri, o dalla ripresa per un rilevamento.
$studyId = (int) ($params['study_id'] ?? 0);
if (!$studyId && !empty($params['capture_id']) && ($c = Capture::find((int) $params['capture_id']))) {
    $studyId = (int) $c['study_id'];
}
// La verifica delle impronte può riguardare tutto l'archivio.
$optional = $type === 'verify_custody' && !$studyId;
if (!$optional && (!$studyId || !Study::find($studyId))) {
    respond_json(['error' => 'Studio non trovato'], 404);
}
Job::purgeOld();
$before = (int) Database::get()->query('SELECT COALESCE(MAX(id), 0) FROM jobs')->fetchColumn();
try {
    $id = Job::start($type, $studyId ?: null, $params);
} catch (JobQueueFull $e) {
    respond_json(['error' => $e->getMessage()], 429);
}
respond_json(['job' => $public(Job::find($id))] + ($id <= $before ? ['existing' => true] : []));
