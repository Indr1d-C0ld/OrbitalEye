<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $studyId = (int) ($_GET['study_id'] ?? 0);
    if (!$studyId) {
        // Senza studio: tutto ciò che si sorveglia da solo, come in schedules.php.
        $stalled = ScheduledDownload::stalledSince();
        respond_json([
            'schedules' => array_map([ApiView::class, 'schedule'], ScheduledDownload::allWithStudy()),
            'series' => array_map([ApiView::class, 'series'], AreaSeries::watchedWithStudy()),
            'sources' => array_map(fn($w) => [
                'study_id' => $w['study_id'], 'study_title' => $w['study_title'], 'kind' => $w['kind'], 'name' => SourceWatch::KINDS[$w['kind']][0],
                'area_name' => $w['area_name'], 'last_ok_at' => ApiView::utc($w['last_ok_at']), 'last_error' => $w['last_error'],
            ], SourceWatch::allWithStudy()),
            'stalled_since' => $stalled ? ApiView::utc($stalled) : null,
        ]);
    }
    $rows = array_map(function ($r) {
        $r['params'] = json_decode($r['params_json'], true);
        unset($r['params_json']);
        return $r;
    }, ScheduledDownload::forStudy($studyId));
    respond_json(['schedules' => $rows]);
}

if ($method === 'POST') {
    $body = json_body();
    $action = $body['action'] ?? 'create';

    if ($action === 'toggle') {
        $id = (int) ($body['id'] ?? 0);
        $sched = $id ? ScheduledDownload::find($id) : null;
        if (!$sched) {
            respond_json(['error' => 'Pianificazione non trovata'], 404);
        }
        // Con "active" esplicito ripetere la richiesta non la annulla.
        $active = is_bool($body['active'] ?? null) ? $body['active'] : !$sched['is_active'];
        ScheduledDownload::setActive($id, $active);
        respond_json(['ok' => true, 'active' => $active]);
    }

    if ($action === 'delete') {
        $id = (int) ($body['id'] ?? 0);
        if (!$id) {
            respond_json(['error' => 'id mancante'], 400);
        }
        ScheduledDownload::delete($id);
        respond_json(['ok' => true]);
    }

    // action === 'create' (default)
    $studyId = (int) ($body['study_id'] ?? 0);
    $study = $studyId ? Study::find($studyId) : null;
    if (!$study) {
        respond_json(['error' => 'Studio non trovato'], 404);
    }
    $source = $body['source'] ?? '';
    if (!in_array($source, ['sentinelhub', 'sentinel1', 'esri'], true)) {
        respond_json(['error' => 'Fonte non valida'], 400);
    }
    $intervalDays = max(1, (int) ($body['interval_days'] ?? 1));
    $duplicateThreshold = max(0.0, min(1.0, (float) ($body['duplicate_threshold'] ?? 0.005)));

    // Parametri "di ricetta" per il cron (vedi cli/run_scheduled_downloads.php).
    // Per Sentinel NON si salvano date: ogni controllo cerca i passaggi
    // successivi all'ultimo scaricato; date_window_days è solo il periodo in
    // cui cercare il primo (e il limite se la ripresa precedente sparisce).
    // Controllata adesso: una pianificazione con un'area sbagliata resterebbe
    // attiva e fallirebbe a ogni giro.
    try {
        $bbox = Study::validBbox($body['bbox'] ?? null);
    } catch (InvalidArgumentException $e) {
        respond_json(['error' => $e->getMessage()], 400);
    }
    $rotation = is_numeric($body['rotation'] ?? 0) ? (float) ($body['rotation'] ?? 0) : 0.0;
    $params = [
        'bbox' => $bbox,
        'rotation' => is_finite($rotation) ? $rotation : 0.0,
        'width' => (int) ($body['width'] ?? 1024),
        'height' => (int) ($body['height'] ?? 1024),
    ];
    if ($source === 'sentinelhub' || $source === 'sentinel1') {
        $params['date_window_days'] = max(1, min(365, (int) ($body['date_window_days'] ?? 30)));
    }
    if ($source === 'sentinelhub') {
        // Nuvole massime SULL'AREA (non sull'intero tassello), in %.
        $params['max_cloud_coverage'] = max(0, min(100, (int) ($body['max_cloud_coverage'] ?? 20)));
    }
    if ($source === 'sentinel1' && isset($body['relative_orbit']) && $body['relative_orbit'] !== '') {
        $params['relative_orbit'] = (int) $body['relative_orbit'];
    }

    // Scarica subito una prima ripresa "base" (così la pianificazione non
    // resta vuota fino al prossimo passaggio del cron, che potrebbe essere
    // anche tra un giorno intero): nessun confronto da fare, è il punto di
    // partenza. Nasce già in carico a questa richiesta, o il cron che partisse
    // adesso la scaricherebbe una seconda volta.
    $runNow = (bool) ($body['run_now'] ?? true);
    $scheduleId = ScheduledDownload::create($studyId, $source, $params, $intervalDays, $duplicateThreshold, $runNow);
    $captureId = null;
    if ($runNow) {
        try {
            $captureId = ScheduleRunner::baseline($scheduleId);
        } catch (CaptureFetchException $e) {
            respond_json(['id' => $scheduleId, 'warning' => 'Pianificazione creata ma il primo scaricamento è fallito: ' . $e->getMessage()], 200);
        }
    }
    respond_json(['id' => $scheduleId, 'baseline_capture_id' => $captureId]);
}

if ($method === 'DELETE') {
    $id = (int) ($_GET['id'] ?? 0);
    if (!$id) {
        respond_json(['error' => 'id mancante'], 400);
    }
    ScheduledDownload::delete($id);
    respond_json(['ok' => true]);
}

respond_json(['error' => 'Metodo non consentito'], 405);
