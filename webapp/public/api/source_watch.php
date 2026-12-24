<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Fonti che uno studio tiene d'occhio da solo (vedi SourceWatch).
 *  POST {study_id, kind: aircraft|hotspots, area, margin_m}  comincia, o cambia area
 *  DELETE {study_id, kind}                                    smette (ciò che è già registrato resta)
 */
$body = json_body();
$study = Study::find((int) ($body['study_id'] ?? 0));
if (!$study) {
    respond_json(['error' => 'Studio non trovato'], 404);
}
$kind = (string) ($body['kind'] ?? '');
if (!isset(SourceWatch::KINDS[$kind])) {
    respond_json(['error' => 'Fonte non valida'], 400);
}
if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    SourceWatch::stop((int) $study['id'], $kind);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        SourceWatch::start($study, $kind, (string) ($body['area'] ?? 'study'), max(0, min(AircraftLog::MAX_MARGIN_M, (float) ($body['margin_m'] ?? 0))));
    } catch (InvalidArgumentException $e) {
        respond_json(['error' => $e->getMessage()], 400);
    }
} else {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
respond_json(['watch' => SourceWatch::publicState((int) $study['id'], $kind)]);
