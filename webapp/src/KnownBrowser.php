<?php

/**
 * I browser da cui si è già entrati, riconosciuti da un cookie a parte.
 *
 * Il freno globale agli accessi (vedi LoginGuard) ferma tutte le reti da cui
 * non è mai entrato nessuno: bastavano una quarantina di errori da indirizzi
 * diversi per tenere fuori anche l'analista che si collega da una rete nuova.
 * Un browser già usato salta quel limite, ma non diventa un modo per provare
 * password: ha il suo conteggio, con le stesse attese.
 *
 * Il cookie da solo non fa entrare. Decade se si cambia la password.
 */
final class KnownBrowser
{
    public const COOKIE = 'ORBITALEYE_BROWSER';
    public const DAYS = 180;
    private const MAX = 20;

    /** Dopo un accesso riuscito. @return string il valore del cookie (per i test) */
    public static function remember(array $user, ?int $now = null): string
    {
        $now ??= time();
        $db = Database::get();
        $value = bin2hex(random_bytes(32));
        $current = self::current($now);
        if ($current !== null) {
            $db->prepare('DELETE FROM known_browsers WHERE id = :id')->execute([':id' => $current]);
        }
        $db->prepare('INSERT INTO known_browsers (user_id, token_hash, credentials, created_at, last_used_at) VALUES (:u, :h, :c, :t, :t)')
            ->execute([':u' => (int) $user['id'], ':h' => hash('sha256', $value), ':c' => Credentials::fingerprint($user), ':t' => $now]);
        $db->prepare('DELETE FROM known_browsers WHERE last_used_at < :old OR id NOT IN (SELECT id FROM known_browsers ORDER BY last_used_at DESC, id DESC LIMIT ' . self::MAX . ')')
            ->execute([':old' => $now - self::DAYS * 86400]);
        if (PHP_SAPI !== 'cli') {
            setcookie(self::COOKIE, $value, [
                'expires' => $now + self::DAYS * 86400,
                'path' => session_get_cookie_params()['path'],
                'secure' => Security::isHttps(),
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
        }
        return $value;
    }

    /** Id del browser che sta chiedendo, null se non lo si conosce. */
    public static function current(?int $now = null): ?int
    {
        $value = $_COOKIE[self::COOKIE] ?? null;
        if (!is_string($value) || !preg_match('/^[0-9a-f]{64}$/D', $value)) {
            return null;
        }
        $stmt = Database::get()->prepare('SELECT b.*, u.password_hash FROM known_browsers b JOIN users u ON u.id = b.user_id WHERE b.token_hash = :h');
        $stmt->execute([':h' => hash('sha256', $value)]);
        $row = $stmt->fetch();
        if (!$row || (int) $row['last_used_at'] < ($now ?? time()) - self::DAYS * 86400
            || !hash_equals(Credentials::fingerprint(['id' => $row['user_id'], 'password_hash' => $row['password_hash']]), $row['credentials'])) {
            return null;
        }
        return (int) $row['id'];
    }
}
