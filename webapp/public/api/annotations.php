<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

$method = $_SERVER['REQUEST_METHOD'];

/** Accetta solo un colore esadecimale #rrggbb: è l'unico formato che
 * l'interfaccia produce (<input type="color">). Serve anche come difesa in
 * profondità — un valore arbitrario finiva in un attributo style lato
 * client, dove poteva introdurre altri attributi. */
function clean_annotation_color($value, string $fallback = '#00fff2'): string
{
    $value = is_string($value) ? trim($value) : '';
    return preg_match('/^#[0-9a-f]{6}$/i', $value) ? strtolower($value) : $fallback;
}

function clean_annotation_text($value): ?string
{
    return is_string($value) && trim($value) !== '' ? trim($value) : null;
}

/** Forme riconosciute dal disegno lato client (analyze.js/study.js): un
 * valore fuori da questo insieme non verrebbe mai disegnato, tanto vale
 * rifiutarlo invece di archiviarlo. */
const ANNOTATION_SHAPES = ['rect', 'polyline', 'polygon', 'measure'];

if ($method === 'POST') {
    $body = json_body();
    $studyId = (int) ($body['study_id'] ?? 0);
    $study = $studyId ? Study::find($studyId) : null;
    if (!$study) {
        respond_json(['error' => 'Studio non trovato'], 404);
    }

    $coords = $body['coords'] ?? null;
    if (!is_array($coords)) {
        respond_json(['error' => 'Coordinate mancanti'], 400);
    }

    $shapeType = (string) ($body['shape_type'] ?? 'rect');
    if (!in_array($shapeType, ANNOTATION_SHAPES, true)) {
        respond_json(['error' => 'Tipo di forma non valido'], 400);
    }

    // Ripresa e confronto devono essere dello stesso studio.
    $captureId = (int) ($body['capture_id'] ?? 0) ?: null;
    $comparisonId = (int) ($body['comparison_id'] ?? 0) ?: null;
    foreach ([[$captureId, fn($i) => Capture::find($i), 'Ripresa non trovata'], [$comparisonId, fn($i) => Comparison::find($i), 'Confronto non trovato']] as [$ref, $find, $missing]) {
        if ($ref !== null && (int) ($find($ref)['study_id'] ?? 0) !== $studyId) {
            respond_json(['error' => "$missing in questo studio"], 404);
        }
    }

    $id = Annotation::create(
        $studyId,
        $captureId,
        $comparisonId,
        (string) ($body['target_image'] ?? 'unknown'),
        $shapeType,
        $coords,
        clean_annotation_color($body['color'] ?? null),
        clean_annotation_text($body['label'] ?? null),
        clean_annotation_text($body['notes'] ?? null)
    );

    respond_json(['id' => $id]);
}

if ($method === 'PUT') {
    // Tutti facoltativi: un campo assente resta com'è, un testo vuoto lo svuota.
    $body = json_body();
    $id = (int) ($body['id'] ?? 0);
    if (!$id || (isset($body['coords']) && !is_array($body['coords']))) {
        respond_json(['error' => 'Dati mancanti'], 400);
    }
    $fields = isset($body['coords']) ? ['coords' => $body['coords']] : [];
    foreach (['label', 'notes'] as $k) {
        if (array_key_exists($k, $body)) {
            $fields[$k] = clean_annotation_text($body[$k]);
        }
    }
    if (isset($body['color'])) {
        $fields['color'] = clean_annotation_color($body['color']);
    }
    if (!Annotation::update($id, $fields)) {
        respond_json(['error' => 'Annotazione non trovata: forse è stata eliminata.'], 404);
    }
    respond_json(['ok' => true]);
}

if ($method === 'DELETE') {
    parse_str(file_get_contents('php://input'), $params);
    $id = (int) ($_GET['id'] ?? $params['id'] ?? 0);
    if (!$id) {
        respond_json(['error' => 'ID mancante'], 400);
    }
    if (!Annotation::delete($id)) {
        respond_json(['error' => 'Annotazione non trovata: forse è già stata eliminata.'], 404);
    }
    respond_json(['ok' => true]);
}

if ($method === 'GET') {
    $studyId = (int) ($_GET['study_id'] ?? 0);
    $target = $_GET['target_image'] ?? null;
    if (!$studyId) {
        respond_json(['error' => 'study_id mancante'], 400);
    }
    $rows = $target ? Annotation::forTarget($studyId, $target) : Annotation::forStudy($studyId);
    foreach ($rows as &$r) {
        $r['coords'] = json_decode($r['coords_json'], true);
        unset($r['coords_json']);
    }
    respond_json(['annotations' => $rows]);
}

respond_json(['error' => 'Metodo non consentito'], 405);
