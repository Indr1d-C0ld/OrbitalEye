<?php

/**
 * Protezioni comuni a tutte le pagine: percorso del cookie, token contro le
 * richieste forgiate, intestazioni HTTP, rete di provenienza.
 *
 * OrbitalEye può stare in una sottocartella di un dominio condiviso con altre
 * applicazioni. Per il browser hanno tutte la stessa origine: SameSite e il
 * controllo di Origin non le distinguono, il token sì. Resta un limite: uno
 * script ostile già in esecuzione in un'altra applicazione dello stesso
 * dominio può leggere le pagine di questa. Lo toglie solo un (sotto)dominio
 * dedicato (vedi README, "Sicurezza").
 */
final class Security
{
    public const COOKIE = 'ORBITALEYE_SID';

    /** Nome usato prima, con percorso "/": il cookie arrivava a tutte le applicazioni del dominio. */
    public const OLD_COOKIE = 'ORBITALEYESESSID';

    private static ?string $nonce = null;

    /** Cartella pubblica di questa installazione ("/orbitaleye/"), dal percorso dello script. */
    public static function cookiePath(string $scriptName): string
    {
        $dir = str_replace('\\', '/', dirname('/' . ltrim($scriptName, '/')));
        if (basename($dir) === 'api') {
            $dir = str_replace('\\', '/', dirname($dir));
        }
        return rtrim($dir, '/') . '/';
    }

    public static function isHttps(): bool
    {
        return (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    /**
     * La richiesta è arrivata in chiaro da un altro computer, e il sito ha un
     * indirizzo HTTPS (https_url in config.php)? Capita con l'indirizzo IP del
     * server: il virtual host rimanda a HTTPS solo il nome. Le richieste del
     * server a se stesso (sonde, un proxy locale) passano.
     */
    public static function mustUseHttps(array $server, mixed $httpsUrl): bool
    {
        return is_string($httpsUrl) && str_starts_with($httpsUrl, 'https://') && !self::isHttps()
            && !in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    }

    /** Prima di aprire la sessione: password e cookie non devono viaggiare in chiaro. */
    public static function requireHttps(): void
    {
        $url = self::config('https_url');
        if (!self::mustUseHttps($_SERVER, $url)) {
            return;
        }
        header('Cache-Control: no-store');
        if (self::isUnsafeMethod() || str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) {
            respond_json(['error' => "Collegamento in chiaro rifiutato: usa $url"], 403);
        }
        header('Location: ' . $url, true, 302);
        exit;
    }

    /** Una voce facoltativa di config.php; se il file non va lo dice bootstrap.php. */
    private static function config(string $key): mixed
    {
        try {
            return Config::get()[$key] ?? null;
        } catch (Throwable $e) {
            return null;
        }
    }

    // ---------- Token contro le richieste forgiate ----------

    /** Token della sessione, creato alla prima richiesta (sessione ancora aperta: vedi bootstrap.php). */
    public static function csrfToken(): string
    {
        if (empty($_SESSION['oe_csrf'])) {
            $_SESSION['oe_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['oe_csrf'];
    }

    /** Campo nascosto per i moduli inviati via POST. */
    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e(self::csrfToken()) . '">';
    }

    /** Il token ricevuto (intestazione delle fetch o campo del modulo) è quello della sessione? */
    public static function csrfValid(): bool
    {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_csrf'] ?? '';
        $expected = $_SESSION['oe_csrf'] ?? '';
        return is_string($sent) && $expected !== '' && hash_equals($expected, $sent);
    }

    public static function isUnsafeMethod(): bool
    {
        return !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /** Ferma ogni richiesta che modifica qualcosa senza il token della sessione. */
    public static function requireCsrf(bool $json): void
    {
        if (!self::isUnsafeMethod() || self::csrfValid()) {
            return;
        }
        $message = 'Pagina non più valida: ricaricala e ripeti l\'operazione.';
        if ($json) {
            respond_json(['error' => $message, 'csrf' => true], 403);
        }
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="it"><meta charset="utf-8"><title>Pagina non più valida</title><p>' . e($message)
            . '</p><p><a href="index.php">Torna alla piattaforma</a></p></html>';
        exit;
    }

    // ---------- Intestazioni ----------

    /** Valore che autorizza gli script di questa pagina: <script nonce="...">. */
    public static function nonce(): string
    {
        return self::$nonce ??= base64_encode(random_bytes(18));
    }

    /**
     * Origini esterne contattate dal browser: le mappe di navigazione Esri e la
     * ricerca dei luoghi (vedi assets/js/map-picker.js). Gli script si
     * autorizzano uno per uno con il nonce, non per origine: sullo stesso
     * dominio possono esserci file di altre applicazioni.
     *
     * Strict-Transport-Security solo se lo chiede config.php (hsts_max_age):
     * il browser lo applica a tutto il dominio, su ogni porta. Un altro
     * servizio in HTTP sullo stesso nome (http://esempio.org:8080) non si
     * aprirebbe più, fino alla scadenza.
     *
     * @return array<string,string>
     */
    public static function headers(): array
    {
        $hsts = (int) self::config('hsts_max_age');
        return ($hsts > 0 && self::isHttps() ? ['Strict-Transport-Security' => "max-age=$hsts"] : []) + [
            'Content-Security-Policy' => implode('; ', [
                "default-src 'self'",
                "script-src 'nonce-" . self::nonce() . "'",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data: blob: https://server.arcgisonline.com",
                "font-src 'self'",
                "connect-src 'self' https://nominatim.openstreetmap.org",
                "object-src 'none'",
                "base-uri 'none'",
                "form-action 'self'",
                "frame-ancestors 'none'",
            ]),
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            // Agli altri siti non si dice da dove si arriva: né la pagina né l'host.
            'Referrer-Policy' => 'same-origin',
            'Cross-Origin-Opener-Policy' => 'same-origin-allow-popups',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ];
    }

    /**
     * Le esportazioni sono link (GET), quindi senza token anti-CSRF, ma lasciano
     * una riga nel registro di custodia: un altro sito, o un'immagine in una
     * pagina dello stesso dominio, poteva riempirlo di esportazioni mai fatte,
     * che poi non si possono togliere. Il browser dice da dove arriva la
     * richiesta; le app e i browser vecchi non mandano l'intestazione.
     */
    public static function exportAllowed(array $server): bool
    {
        return in_array($server['HTTP_SEC_FETCH_SITE'] ?? 'none', ['same-origin', 'none'], true)
            && in_array($server['HTTP_SEC_FETCH_DEST'] ?? 'document', ['document', 'empty'], true);
    }

    public static function requireExportAllowed(): void
    {
        if (!self::exportAllowed($_SERVER)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            exit('Le esportazioni si avviano dalle pagine di OrbitalEye.');
        }
    }

    public static function sendHeaders(): void
    {
        foreach (self::headers() as $name => $value) {
            header("$name: $value");
        }
        header_remove('X-Powered-By');
    }

    // ---------- Provenienza ----------

    /**
     * Rete da cui arriva la richiesta: l'indirizzo IPv4, o i primi 64 bit di un
     * IPv6 (un solo utente ne ha a disposizione miliardi). Solo REMOTE_ADDR:
     * le intestazioni X-Forwarded-* le scrive chi vuole. Dietro un reverse
     * proxy serve mod_remoteip (vedi README).
     */
    public static function clientNetwork(?string $address = null): string
    {
        $packed = @inet_pton($address ?? $_SERVER['REMOTE_ADDR'] ?? '');
        if ($packed === false) {
            return 'sconosciuta';
        }
        if (strlen($packed) === 16) {
            if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
                return (string) inet_ntop(substr($packed, 12)); // IPv4 scritto come IPv6
            }
            return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return (string) inet_ntop($packed);
    }
}
