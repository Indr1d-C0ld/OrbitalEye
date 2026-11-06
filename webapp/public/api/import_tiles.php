<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();
session_write_close();

/**
 * Riceve a pezzi un archivio di tasselli (vedi TileImporter):
 *  POST chunk (file), offset, upload_id (assente per il primo pezzo)
 * L'import vero e proprio è il lavoro in background 'import_tiles'.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
if (empty($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
    respond_json(['error' => 'Caricamento del file non riuscito'], 400);
}
try {
    respond_json(TileImporter::appendChunk(
        isset($_POST['upload_id']) ? (string) $_POST['upload_id'] : null,
        (int) ($_POST['offset'] ?? -1),
        $_FILES['chunk']['tmp_name']
    ));
} catch (InvalidArgumentException $e) {
    respond_json(['error' => $e->getMessage()], 400);
}
