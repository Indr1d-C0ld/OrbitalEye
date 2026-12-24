<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Catena di custodia (vedi Custody):
 *  POST {action:'verify', capture_id}     confronta i file di una ripresa con le impronte
 *  POST {action:'seal', id, hash}         il registro contiene ancora la riga di un sigillo?
 * La verifica di tutto l'archivio è il lavoro in background 'verify_custody'.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}
$body = json_body();
switch ($body['action'] ?? '') {
    case 'verify':
        $id = (int) ($body['capture_id'] ?? 0);
        if (!$id || !Capture::find($id)) {
            respond_json(['error' => 'Ripresa non trovata'], 404);
        }
        Custody::recordMissing($id); // archiviata prima della catena di custodia
        $r = Custody::verifyCapture($id);
        if (!$r['files']) {
            respond_json(['error' => 'Nessun file di questa ripresa è leggibile: non c\'è niente da verificare.'], 409);
        }
        respond_json($r);
        // no break: respond_json termina
    case 'seal':
        $hash = strtolower(trim((string) ($body['hash'] ?? '')));
        if (!preg_match('/^[0-9a-f]{64}$/', $hash) || (int) ($body['id'] ?? 0) < 1) {
            respond_json(['error' => 'Servono il numero della riga e la sua impronta (64 cifre esadecimali).'], 400);
        }
        $log = Custody::verifyLog();
        respond_json(['matches' => $log['ok'] && Custody::sealMatches((int) $body['id'], $hash), 'log_ok' => $log['ok'], 'broken_id' => $log['broken_id']]);
        // no break: respond_json termina
    default:
        respond_json(['error' => 'Azione non valida'], 400);
}
