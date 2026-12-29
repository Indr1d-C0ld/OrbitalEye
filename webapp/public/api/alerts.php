<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Alert:
 *  GET  ?since_id=N&limit=N              i più recenti (200 al massimo), solo quelli dopo N
 *  POST {action: 'mark_read', id}        uno
 *  POST {action: 'mark_all_read', up_to_id}  tutti fino a quello, il più recente mostrato
 */
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $limit = max(1, min(200, (int) ($_GET['limit'] ?? 200)));
    respond_json(['alerts' => array_map(ApiView::alert(...), Alert::recent($limit, max(0, (int) ($_GET['since_id'] ?? 0)))), 'unread_count' => Alert::unreadCount()]);
}

if ($method === 'POST') {
    $body = json_body();
    $action = $body['action'] ?? '';
    if ($action === 'mark_read') {
        $id = (int) ($body['id'] ?? 0);
        if (!$id) {
            respond_json(['error' => 'id mancante'], 400);
        }
        Alert::markRead($id);
        respond_json(['ok' => true]);
    }
    if ($action === 'mark_all_read') {
        $upTo = (int) ($body['up_to_id'] ?? 0);
        if ($upTo <= 0) {
            respond_json(['error' => 'up_to_id mancante: indica l\'ultimo alert mostrato.'], 400);
        }
        Alert::markAllRead($upTo);
        respond_json(['ok' => true]);
    }
    respond_json(['error' => 'Azione non valida'], 400);
}

respond_json(['error' => 'Metodo non consentito'], 405);
