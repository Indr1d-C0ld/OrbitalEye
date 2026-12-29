<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Confronti:
 *  GET ?id=N        uno, con le immagini allineate, le zone cambiate e gli oggetti
 *  GET [?q=testo]   la libreria: quelli salvati, di tutti gli studi
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
if (isset($_GET['id'])) {
    $comparison = Comparison::find((int) $_GET['id']);
    if (!$comparison) {
        respond_json(['error' => 'Confronto non trovato'], 404);
    }
    respond_json(['comparison' => ApiView::comparisonDetail($comparison)]);
}
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
respond_json(['comparisons' => array_map(
    fn($k) => ApiView::comparisonRow($k) + ['study_title' => $k['study_title'] ?? null],
    array_slice(Comparison::library($q !== '' ? $q : null), 0, 300)
)]);
