<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Serie temporali Sentinel di uno studio (vedi AreaSeries).
 *  GET ?study_id=N        elenco, senza i valori
 *  GET ?id=N              una serie con valori, atteso e anomalie
 *  GET ?id=N&format=csv   i valori in CSV
 *  POST {action: 'estimate', study_id, area, sensors, years}   costo previsto
 *  POST {action: 'watch', id, watch, sensitivity}              sorveglianza
 *  DELETE {id}
 * Creazione e aggiornamento sono lavori in background (api/jobs.php, "series").
 */
$method = $_SERVER['REQUEST_METHOD'];

$summary = fn(array $s) => array_diff_key($s, ['alerted' => 1, 'ring' => 1]) + ['km2' => round(GisExport::areaM2($s['ring']) / 1e6, 3)];

if ($method === 'GET') {
    if (!empty($_GET['id'])) {
        $series = AreaSeries::find((int) $_GET['id']);
        if (!$series) {
            respond_json(['error' => 'Serie non trovata'], 404);
        }
        if (($_GET['format'] ?? '') === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="orbitaleye_serie_' . $series['id'] . '_' . ExportBuilder::slug($series['name']) . '.csv"');
            echo AreaSeries::csv($series);
            exit;
        }
        respond_json(['series' => $summary($series)] + AreaSeries::analyse($series));
    }
    $studyId = (int) ($_GET['study_id'] ?? 0);
    if (!$studyId || !Study::find($studyId)) {
        respond_json(['error' => 'Studio non trovato'], 404);
    }
    respond_json(['series' => array_map($summary, AreaSeries::forStudy($studyId))]);
}

$body = json_body();
if ($method === 'POST' && ($body['action'] ?? '') === 'estimate') {
    $study = Study::find((int) ($body['study_id'] ?? 0));
    if (!$study) {
        respond_json(['error' => 'Studio non trovato'], 404);
    }
    try {
        respond_json(AreaSeries::estimate(AreaSeries::validate($study, $body)));
    } catch (InvalidArgumentException $e) {
        respond_json(['error' => $e->getMessage()], 400);
    } catch (PythonServiceException $e) {
        respond_json(['error' => $e->getMessage()], 502);
    }
}

$series = AreaSeries::find((int) ($body['id'] ?? 0));
if (!$series) {
    respond_json(['error' => 'Serie non trovata'], 404);
}
if ($method === 'POST' && ($body['action'] ?? '') === 'watch') {
    try {
        AreaSeries::setWatch($series['id'], !empty($body['watch']), is_string($body['sensitivity'] ?? null) ? $body['sensitivity'] : $series['sensitivity']);
    } catch (InvalidArgumentException $e) {
        respond_json(['error' => $e->getMessage()], 400);
    }
    respond_json(['series' => $summary(AreaSeries::find($series['id']))]);
}
if ($method === 'DELETE') {
    AreaSeries::delete($series['id']);
    respond_json(['ok' => true]);
}
respond_json(['error' => 'Metodo non consentito'], 405);
