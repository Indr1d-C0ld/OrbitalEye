<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}

$body = json_body();
$captureId = (int) ($body['capture_id'] ?? 0);
$capture = $captureId ? Capture::find($captureId) : null;
if (!$capture) {
    respond_json(['error' => 'Ripresa non trovata'], 404);
}

try {
    $steps = EnhancementSteps::fromList($body['steps'] ?? []);
    $relativePath = Enhancement::apply($capture, $steps);
} catch (InvalidArgumentException $e) {
    respond_json(['error' => $e->getMessage()], 400);
} catch (PythonServiceException $e) {
    respond_json(['error' => $e->getMessage()], 502);
}

// Modalità anteprima: elabora e ritorna il risultato senza creare subito una
// ripresa permanente, così si possono provare i filtri liberamente prima di
// decidere se tenerli (vedi save_enhanced_capture.php per il salvataggio
// esplicito una volta soddisfatti del risultato).
if (!empty($body['preview'])) {
    respond_json([
        'preview' => true,
        'relative_path' => $relativePath,
        'url' => storage_url($relativePath),
    ]);
}

$newId = Enhancement::save($capture, $relativePath, $steps, trim($body['label'] ?? ''));

respond_json([
    'id' => $newId,
    'relative_path' => $relativePath,
    'url' => storage_url($relativePath),
]);
