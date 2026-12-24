<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Animazioni di uno studio (vedi Animation).
 *  GET ?id=N&file=mp4|gif|cover[&download=1]   il file, anche a pezzi
 *  POST {id, title}                             cambia il titolo
 *  DELETE {id}
 * La composizione è un lavoro in background (api/jobs.php, "animation").
 */
$method = $_SERVER['REQUEST_METHOD'];
$body = in_array($method, ['GET', 'HEAD'], true) ? $_GET : json_body();
$animation = Animation::find((int) ($body['id'] ?? 0));
if (!$animation) {
    respond_json(['error' => 'Animazione non trovata'], 404);
}
switch ($method) {
    case 'GET':
    case 'HEAD':
        Animation::send($animation, (string) ($_GET['file'] ?? 'mp4'), !empty($_GET['download']));
    case 'POST':
        try {
            Animation::rename($animation['id'], is_string($body['title'] ?? null) ? $body['title'] : '');
        } catch (InvalidArgumentException $e) {
            respond_json(['error' => $e->getMessage()], 400);
        }
        respond_json(['ok' => true]);
    case 'DELETE':
        Animation::delete($animation['id']);
        respond_json(['ok' => true]);
    default:
        respond_json(['error' => 'Metodo non consentito'], 405);
}
