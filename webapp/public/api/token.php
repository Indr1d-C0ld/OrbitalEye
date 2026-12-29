<?php
require __DIR__ . '/../../src/bootstrap.php';

/**
 * Collegamento di un'app (vedi ApiToken):
 *  GET                                    che cosa risponde a questo indirizzo; senza accesso
 *  POST {username, password, device}      accesso: rende il gettone, una volta sola
 *  DELETE                                 scollega il dispositivo che lo chiede
 */
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    respond_json(['app' => 'orbitaleye', 'api' => ApiView::API_VERSION, 'ready' => Auth::hasAnyUser()]);
}

if ($method === 'POST') {
    // Un'intestazione propria: una pagina di un altro sito non la può mandare
    // senza il permesso del server, quindi non può consumare i tentativi
    // dell'operatore facendoli partire dal suo browser.
    if (($_SERVER['HTTP_X_ORBITALEYE_APP'] ?? '') !== '1') {
        respond_json(['error' => 'Richiesta non valida.'], 400);
    }
    $body = json_body();
    $username = is_string($body['username'] ?? null) ? trim($body['username']) : '';
    $password = is_string($body['password'] ?? null) ? $body['password'] : '';
    $user = $username !== '' && $password !== '' ? Auth::credentials($username, $password) : null;
    if (!$user) {
        $wait = LoginGuard::wait(LoginGuard::source());
        if ($wait > 0) {
            header('Retry-After: ' . $wait);
            respond_json(['error' => 'Troppi tentativi falliti. Riprova tra ' . (int) ceil($wait / 60) . ' minuti.', 'wait' => $wait], 429);
        }
        respond_json(['error' => 'Credenziali non valide.'], 401);
    }
    header('Cache-Control: no-store');
    respond_json([
        'token' => ApiToken::issue($user, is_string($body['device'] ?? null) ? $body['device'] : '', Security::clientNetwork()),
        'username' => $user['username'],
        'api' => ApiView::API_VERSION,
    ]);
}

if ($method === 'DELETE') {
    Auth::requireLogin();
    if (empty($_SESSION['oe_device'])) {
        respond_json(['error' => 'Solo un\'app può scollegarsi da qui: gli altri dispositivi si revocano da Impostazioni.'], 400);
    }
    ApiToken::revoke((int) $_SESSION['oe_device']);
    respond_json(['ok' => true]);
}

respond_json(['error' => 'Metodo non consentito'], 405);
