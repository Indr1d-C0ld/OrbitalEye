<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Cronologia di uno studio da tutte le fonti (vedi StudyTimeline).
 *  GET ?study_id=N[&from=&to=][&kinds=capture,ship][&format=csv]
 */
$study = Study::find((int) ($_GET['study_id'] ?? 0));
if (!$study) {
    respond_json(['error' => 'Studio non trovato'], 404);
}
$id = (int) $study['id'];
$kinds = array_values(array_intersect(array_keys(StudyTimeline::KINDS), explode(',', is_string($_GET['kinds'] ?? null) ? $_GET['kinds'] : '')));
$events = StudyTimeline::forStudy($id, iso_date($_GET['from'] ?? null), iso_date($_GET['to'] ?? null), $kinds);
if (($_GET['format'] ?? '') === 'csv') {
    Csv::send(StudyTimeline::csv($events), "orbitaleye_cronologia_$id.csv");
}
respond_json(['events' => array_slice($events, 0, 500), 'total' => count($events)]);
