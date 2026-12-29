<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}

$body = json_body();
$captureAId = (int) ($body['capture_a_id'] ?? 0);
$captureBId = (int) ($body['capture_b_id'] ?? 0);
$captureA = $captureAId ? Capture::find($captureAId) : null;
$captureB = $captureBId ? Capture::find($captureBId) : null;
if (!$captureA || !$captureB) {
    respond_json(['error' => 'Riprese non trovate'], 404);
}

try {
    $points = ManualControlPoints::clean($body['points'] ?? []);
    if (count($points) < 3) {
        respond_json(['error' => 'Servono almeno 3 punti di controllo'], 400);
    }
    $result = ManualControlPoints::preview($captureA, $captureB, $points);
} catch (InvalidArgumentException $e) {
    respond_json(['error' => $e->getMessage()], 400);
} catch (PythonServiceException $e) {
    respond_json(['error' => $e->getMessage()], 502);
}

respond_json([
    'method' => $result['method'],
    'urls' => [
        'aligned_b' => storage_url($result['paths']['aligned_b']),
        'blend' => storage_url($result['paths']['blend']),
    ],
]);
