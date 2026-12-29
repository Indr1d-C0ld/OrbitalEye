<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Studi:
 *  GET                                         elenco, dal più recente
 *  GET ?id=N                                   uno studio con riprese, confronti, zone, fonti
 *  POST {title, area_name, notes, bbox}        nuovo studio; bbox [ovest, sud, est, nord] facoltativa
 *  PUT {id, title?, area_name?, notes?}         cambia solo ciò che si indica
 * Per eliminarne uno: api/delete.php.
 */
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (!isset($_GET['id'])) {
        respond_json(['studies' => ApiView::studies()]);
    }
    $study = Study::find((int) $_GET['id']);
    if (!$study) {
        respond_json(['error' => 'Studio non trovato'], 404);
    }
    respond_json(['study' => ApiView::study($study)]);
}

if ($method === 'POST') {
    $body = json_body();
    $text = fn(string $k) => is_string($body[$k] ?? null) && trim($body[$k]) !== '' ? trim($body[$k]) : null;
    try {
        $bbox = isset($body['bbox']) ? Study::validBbox($body['bbox']) : null;
        if ($text('title') === null) {
            throw new InvalidArgumentException('Il titolo dello studio è obbligatorio.');
        }
    } catch (InvalidArgumentException $e) {
        respond_json(['error' => $e->getMessage()], 400);
    }
    respond_json(['id' => Study::create($text('title'), $text('area_name'), $bbox, $text('notes'))], 201);
}

if ($method === 'PUT') {
    $body = json_body();
    $fields = [];
    foreach (['title', 'area_name', 'notes'] as $k) {
        if (array_key_exists($k, $body)) {
            $fields[$k] = is_string($body[$k]) && trim($body[$k]) !== '' ? trim($body[$k]) : null;
        }
    }
    if (array_key_exists('title', $fields) && $fields['title'] === null) {
        respond_json(['error' => 'Il titolo dello studio è obbligatorio.'], 400);
    }
    if (!Study::update((int) ($body['id'] ?? 0), $fields)) {
        respond_json(['error' => 'Studio non trovato'], 404);
    }
    respond_json(['ok' => true]);
}

respond_json(['error' => 'Metodo non consentito'], 405);
