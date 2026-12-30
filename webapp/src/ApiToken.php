<?php

/**
 * Accesso delle app (vedi app-android/): un gettone per dispositivo al posto
 * del cookie di sessione e del token CSRF, che servono ai browser.
 *
 * - Nel database resta solo la sua impronta SHA-256.
 * - Vale per i dati (api/, media.php, export_*.php), mai per le pagine: con un
 *   gettone rubato non si aprono le Impostazioni e non si cambia la password.
 * - Decade se si cambia la password, se si revoca da Impostazioni o dopo
 *   IDLE_DAYS senza essere usato.
 */
final class ApiToken
{
    public const IDLE_DAYS = 90;
    /** Oltre, si toglie il dispositivo che non si usa da più tempo. */
    public const MAX_DEVICES = 20;
    private const PREFIX = 'oe1_';
    /** L'ultimo uso si annota al massimo ogni tanto, non a ogni richiesta. */
    private const TOUCH_SECONDS = 600;

    /** @return string il gettone: si vede solo adesso */
    public static function issue(array $user, string $device, string $network, ?int $now = null): string
    {
        $now ??= time();
        $token = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $db = Database::get();
        $db->prepare('INSERT INTO api_tokens (user_id, device, token_hash, credentials, created_at, last_used_at, last_network)
            VALUES (:u, :d, :h, :c, :t, :t, :n)')->execute([
            ':u' => (int) $user['id'], ':d' => self::deviceName($device), ':h' => hash('sha256', $token),
            ':c' => Credentials::fingerprint($user), ':t' => $now, ':n' => $network,
        ]);
        $db->prepare('DELETE FROM api_tokens WHERE user_id = :u AND id NOT IN
            (SELECT id FROM api_tokens WHERE user_id = :u ORDER BY last_used_at DESC, id DESC LIMIT ' . self::MAX_DEVICES . ')')
            ->execute([':u' => (int) $user['id']]);
        return $token;
    }

    /** Il nome che il telefono dice di sé: solo testo, breve. */
    private static function deviceName(string $name): string
    {
        $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name));
        return $name === '' ? 'Dispositivo' : mb_substr($name, 0, 60);
    }

    /**
     * Il gettone è valido? Rende la sua riga, con username.
     * @return array{id:int, user_id:int, device:string, username:string}|null
     */
    public static function authenticate(string $token, string $network, ?int $now = null): ?array
    {
        $now ??= time();
        if (!str_starts_with($token, self::PREFIX) || strlen($token) > 100) {
            return null;
        }
        $db = Database::get();
        $stmt = $db->prepare('SELECT t.*, u.username, u.password_hash FROM api_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = :h');
        $stmt->execute([':h' => hash('sha256', $token)]);
        $row = $stmt->fetchAll()[0] ?? null;
        if (!$row) {
            return null;
        }
        $user = ['id' => $row['user_id'], 'password_hash' => $row['password_hash']];
        if (!hash_equals(Credentials::fingerprint($user), $row['credentials']) || (int) $row['last_used_at'] < $now - self::IDLE_DAYS * 86400) {
            self::revoke((int) $row['id']);
            return null;
        }
        if ((int) $row['last_used_at'] < $now - self::TOUCH_SECONDS || $row['last_network'] !== $network) {
            $db->prepare('UPDATE api_tokens SET last_used_at = :t, last_network = :n WHERE id = :id')
                ->execute([':t' => $now, ':n' => $network, ':id' => $row['id']]);
        }
        return ['id' => (int) $row['id'], 'user_id' => (int) $row['user_id'], 'device' => $row['device'], 'username' => $row['username']];
    }

    public static function revoke(int $id): void
    {
        Database::get()->prepare('DELETE FROM api_tokens WHERE id = :id')->execute([':id' => $id]);
    }

    /** I dispositivi collegati, per Impostazioni: prima quello usato più di recente. */
    public static function devices(int $userId): array
    {
        $stmt = Database::get()->prepare('SELECT id, device, created_at, last_used_at, last_network FROM api_tokens WHERE user_id = :u ORDER BY last_used_at DESC, id DESC');
        $stmt->execute([':u' => $userId]);
        return $stmt->fetchAll();
    }

    /**
     * Il gettone presentato con la richiesta, null se non c'è o se lo script non
     * è fra quelli aperti alle app. Apache con mod_php non mette Authorization
     * in $_SERVER, e con PHP-FPM la toglie: si leggono le intestazioni vere, e
     * l'app lo manda anche in X-OrbitalEye-Token.
     */
    public static function fromRequest(): ?string
    {
        if (!self::allowedScript($_SERVER['SCRIPT_NAME'] ?? '')) {
            return null;
        }
        $headers = function_exists('getallheaders') ? array_change_key_case(getallheaders()) : [];
        $sent = $_SERVER['HTTP_X_ORBITALEYE_TOKEN'] ?? $headers['x-orbitaleye-token'] ?? null;
        if ($sent === null) {
            $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $headers['authorization'] ?? '';
            $sent = preg_match('/^Bearer\s+(\S+)$/i', trim((string) $auth), $m) ? $m[1] : null;
        }
        return is_string($sent) && $sent !== '' ? $sent : null;
    }

    public static function allowedScript(string $scriptName): bool
    {
        return (bool) preg_match('#/(?:api/[a-z0-9_]+|media|export_[a-z_]+)\.php$#D', '/' . ltrim($scriptName, '/'));
    }
}
