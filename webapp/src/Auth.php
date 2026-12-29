<?php

final class Auth
{
    public static function hasAnyUser(): bool
    {
        $stmt = Database::get()->query('SELECT COUNT(*) AS c FROM users');
        return (int) $stmt->fetch()['c'] > 0;
    }

    /** Hash bcrypt precalcolato (costo 12, come quelli generati da
     * password_hash con PASSWORD_DEFAULT): serve solo a rendere uguale il
     * tempo di risposta per utenti esistenti e inesistenti. */
    private const TIMING_DUMMY_HASH = '$2y$12$lChyXAxn0//sE1nlyatwoOpkjDJ0MyScGjM1O.CQg8Wa9MS6iOTXC';

    /**
     * Verifica le credenziali SENZA toccare la sessione: serve a
     * ricontrollare la password corrente (es. cambio password) senza
     * l'effetto collaterale di session_regenerate_id(), che rigenera l'id e
     * scollega le altre schede aperte.
     */
    public static function verify(string $username, string $password): bool
    {
        $stmt = Database::get()->prepare('SELECT * FROM users WHERE username = :u');
        $stmt->execute([':u' => $username]);
        $user = $stmt->fetch();

        if (!$user) {
            // Verifica contro un hash fittizio con lo STESSO algoritmo e costo
            // di quelli reali: senza, un utente inesistente risponde molto più
            // in fretta, rivelando quali username esistono. (Il precedente
            // hash fisso aveva costo 10 contro il 12 di quelli reali: 75 ms
            // contro 320 ms, differenza misurabile.)
            password_verify($password, self::TIMING_DUMMY_HASH);
            return false;
        }
        return password_verify($password, $user['password_hash']);
    }

    /** La richiesta porta il gettone di un'app (vedi ApiToken)? Allora niente cookie, sessione o CSRF. */
    private static ?string $token = null;

    /**
     * Da bootstrap.php, prima di aprire la sessione. Con un gettone la sessione
     * non si apre affatto, neanche se il gettone non vale: chi ne presentasse uno
     * inventato insieme al cookie salterebbe altrimenti il controllo CSRF.
     */
    public static function useToken(): bool
    {
        self::$token = ApiToken::fromRequest();
        return self::$token !== null;
    }

    /**
     * Accesso: verifica le credenziali e apre la sessione. False se sono
     * sbagliate o se la rete deve aspettare (vedi LoginGuard).
     */
    public static function attempt(string $username, string $password): bool
    {
        $user = self::credentials($username, $password);
        if (!$user) {
            return false;
        }
        self::open($user);
        KnownBrowser::remember($user);
        return true;
    }

    /** Verifica le credenziali con il freno ai tentativi: l'utente, o null. */
    public static function credentials(string $username, string $password): ?array
    {
        $network = Security::clientNetwork();
        $attempt = LoginGuard::begin(LoginGuard::source());
        if ($attempt === null) {
            return null;
        }
        if (!self::verify($username, $password)) {
            // Nel log di Apache, per chi vuole collegarci fail2ban. Senza il
            // nome digitato: a volte è la password, scritta nel campo sbagliato.
            error_log("OrbitalEye: accesso rifiutato da $network");
            return null;
        }
        LoginGuard::succeeded($attempt, $network);
        return self::userByName($username);
    }

    private static function userByName(string $username): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM users WHERE username = :u');
        $stmt->execute([':u' => $username]);
        return $stmt->fetch() ?: [];
    }

    /** Lega la sessione all'utente, con un id e un token nuovi. */
    private static function open(array $user): void
    {
        session_regenerate_id(true);
        unset($_SESSION['oe_csrf']);
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['oe_auth'] = self::fingerprint($user);
        Security::csrfToken();
    }

    /**
     * Impronta delle credenziali con cui la sessione è stata aperta. Fa due cose:
     *  - cambiando la password cambia, quindi le altre sessioni si chiudono;
     *  - distingue le sessioni di OrbitalEye. Le applicazioni PHP dello stesso
     *    server tengono le sessioni nella stessa cartella: bastava presentare
     *    qui l'id di una sessione di un'altra, con un suo "user_id", per
     *    entrare senza password.
     */
    public static function fingerprint(array $user): string
    {
        return hash_hmac('sha256', $user['id'] . '|' . $user['password_hash'], 'orbitaleye-session');
    }

    public static function check(): bool
    {
        if (self::$token !== null) {
            $device = ApiToken::authenticate(self::$token, Security::clientNetwork());
            if (!$device) {
                return false;
            }
            // Solo in memoria, per chi legge chi sta operando (vedi Custody::actor).
            $_SESSION = ['user_id' => $device['user_id'], 'username' => $device['username'] . ' (app, ' . $device['device'] . ')', 'oe_device' => $device['id']];
            return true;
        }
        if (!isset($_SESSION['user_id'], $_SESSION['oe_auth']) || !is_string($_SESSION['oe_auth'])) {
            return false;
        }
        $stmt = Database::get()->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute([':id' => $_SESSION['user_id']]);
        $user = $stmt->fetch();
        return $user && hash_equals(self::fingerprint($user), $_SESSION['oe_auth']);
    }

    /** Apre la sessione PHP con il cookie limitato alla cartella di OrbitalEye. */
    public static function startSession(): void
    {
        try {
            $path = Config::get()['cookie_path'] ?? null;
        } catch (Throwable $e) {
            $path = null; // l'errore di configurazione lo mostra bootstrap.php
        }
        session_start([
            'name' => Security::COOKIE,
            'cookie_path' => $path ?: Security::cookiePath($_SERVER['SCRIPT_NAME'] ?? '/'),
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            // Su HTTPS il cookie non deve poter viaggiare in chiaro. In base
            // alla connessione in corso, non fisso: l'app resta raggiungibile
            // anche via HTTP (accesso per IP), dove un flag Secure impedirebbe
            // l'accesso.
            'cookie_secure' => Security::isHttps(),
            // Un id scelto da altri non viene accettato.
            'use_strict_mode' => true,
        ]);
        if (isset($_COOKIE[Security::OLD_COOKIE])) {
            setcookie(Security::OLD_COOKIE, '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        }
    }

    public static function logout(): void
    {
        $_SESSION = [];
        // Senza questo il cookie resta nel browser dopo il logout, puntando a
        // una sessione distrutta: innocuo di per sé, ma è il cookie stesso a
        // dover sparire.
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $p['path'],
                'domain' => $p['domain'],
                'secure' => $p['secure'],
                'httponly' => $p['httponly'],
                'samesite' => $p['samesite'] ?: 'Lax',
            ]);
        }
        session_destroy();
    }

    /** Una richiesta che si aspetta JSON (fetch dal browser verso api/*)
     * non deve ricevere un redirect HTML alla pagina di login: fetch lo
     * segue in silenzio e il chiamante si ritrova a fare res.json() su una
     * pagina HTML, con un errore di parsing incomprensibile — o, peggio,
     * con un salvataggio fallito senza che nulla lo segnali. */
    private static function wantsJson(): bool
    {
        if (self::$token !== null) {
            return true;
        }
        if (str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
            return true;
        }
        return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    }

    public static function requireLogin(): void
    {
        if (self::check()) {
            // Un gettone non lo manda il browser da solo: nessuna richiesta da forgiare.
            if (self::$token === null) {
                Security::requireCsrf(self::wantsJson());
            }
            // Da qui la sessione serve solo in lettura: rilasciarla subito evita
            // che un'operazione lunga (download, confronto) blocchi tutte le
            // altre pagine della stessa sessione.
            session_write_close();
            return;
        }
        $hasUser = self::hasAnyUser();
        if (self::wantsJson()) {
            respond_json([
                'error' => $hasUser
                    ? (self::$token !== null ? 'Dispositivo non più collegato: accedi di nuovo.' : 'Sessione scaduta: ricarica la pagina e accedi di nuovo.')
                    : 'Applicazione non ancora configurata.',
                'auth_required' => true,
            ], 401);
        }
        header('Location: ' . ($hasUser ? 'login.php' : 'setup.php'));
        exit;
    }

    /** Cambia la password: le altre sessioni si chiudono, questa continua con un id nuovo. */
    public static function changePassword(int $userId, string $newPassword): void
    {
        $db = Database::get();
        $db->prepare('UPDATE users SET password_hash = :p WHERE id = :id')
            ->execute([':p' => password_hash($newPassword, PASSWORD_DEFAULT), ':id' => $userId]);
        if (PHP_SAPI === 'cli') {
            return;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::startSession();
        }
        $stmt = $db->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetchAll()[0];
        self::open($user);
        KnownBrowser::remember($user);
        session_write_close();
    }
}
