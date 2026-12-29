<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}

$body = json_body();
$sourceCaptureId = (int) ($body['source_capture_id'] ?? 0);
$relativePath = trim($body['relative_path'] ?? '');

$sourceCapture = $sourceCaptureId ? Capture::find($sourceCaptureId) : null;
if (!$sourceCapture) {
    respond_json(['error' => 'Ripresa di origine non trovata'], 404);
}
if ($relativePath === '' || strpos($relativePath, '..') !== false || strpos($relativePath, 'processed/') !== 0) {
    respond_json(['error' => 'Percorso anteprima non valido'], 400);
}
$full = Config::storageRoot() . '/' . $relativePath;
if (!is_file($full)) {
    respond_json(['error' => 'File di anteprima non trovato (potrebbe essere scaduto: riapplica i filtri)'], 404);
}

// Un doppio clic su "salva" creava due riprese dello stesso file: la seconda
// richiesta aspetta la prima e ne rende la ripresa.
[$id, $existing] = Database::atomic(function () use ($body, $sourceCapture, $relativePath): array {
    $saved = Database::get()->prepare('SELECT id FROM captures WHERE relative_path = :p AND study_id = :s ORDER BY id LIMIT 1');
    $saved->execute([':p' => $relativePath, ':s' => (int) $sourceCapture['study_id']]);
    if ($found = (int) $saved->fetchColumn()) {
        return [$found, true];
    }
    $steps = is_array($body['steps'] ?? null) ? $body['steps'] : null;
    return [Enhancement::save($sourceCapture, $relativePath, $steps, trim($body['label'] ?? '')), false];
});

respond_json(['id' => $id, 'relative_path' => $relativePath, 'url' => storage_url($relativePath)] + ($existing ? ['existing' => true] : []));
