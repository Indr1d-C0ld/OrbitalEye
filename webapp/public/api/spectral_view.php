<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Indici e falsi colori di una ripresa Sentinel-2 (vedi SpectralView): POST {capture_id, mode}. Per i fuochi (modalità
 * "fire") anche posizione e superficie di ogni gruppo di punti roventi.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}

$body = json_body();
$captureId = (int) ($body['capture_id'] ?? 0);
$mode = $body['mode'] ?? 'ndvi';
if (!is_string($mode) || !isset(SpectralView::MODES[$mode])) {
    respond_json(['error' => 'Modalità non valida'], 400);
}
$capture = $captureId ? Capture::find($captureId) : null;
if (!$capture) {
    respond_json(['error' => 'Ripresa non trovata'], 404);
}

try {
    $view = SpectralView::compute($capture, $mode);
} catch (InvalidArgumentException $e) {
    respond_json(['error' => $e->getMessage()], 400);
} catch (PythonServiceException $e) {
    respond_json(['error' => $e->getMessage()], 502);
}
respond_json($view + ['url' => storage_url($view['relative_path'])]);
