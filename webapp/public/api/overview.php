<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/** GET: stato della piattaforma, ultimi alert, lavori in corso (vedi ApiView::overview). */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
respond_json(ApiView::overview());
