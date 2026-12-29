<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/** GET ?id=N: una ripresa con provenienza, scala, coordinate, oggetti, verifiche e annotazioni (vedi ApiView::captureDetail). */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
$capture = Capture::find((int) ($_GET['id'] ?? 0));
if (!$capture) {
    respond_json(['error' => 'Ripresa non trovata'], 404);
}
respond_json(['capture' => ApiView::captureDetail($capture)]);
