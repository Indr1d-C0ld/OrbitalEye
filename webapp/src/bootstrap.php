<?php

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');

// Fuso orario dell'applicazione: influenza date() e i confronti/formattazioni
// fatti da qui in poi (il server può girare in UTC — è il default di questo
// PHP — ma l'interfaccia deve mostrare sempre l'ora italiana).
date_default_timezone_set('Europe/Rome');

spl_autoload_register(function (string $class) {
    $path = __DIR__ . '/' . $class . '.php';
    if (file_exists($path)) {
        require $path;
    }
});

// Sessione solo per le richieste web: cron, lavori in background e test non ne
// hanno bisogno, e un'app si presenta con il suo gettone (vedi ApiToken).
if (PHP_SAPI !== 'cli') {
    Security::requireHttps();
    if (Auth::useToken()) {
        $_SESSION = [];
    } else {
        Auth::startSession();
        Security::csrfToken();
    }
    Security::sendHeaders();
} else {
    $_SESSION = [];
}

/** Dati per uno script della pagina: con "<" non scritto com'è, un'etichetta
 * che contiene "<!--<script>" non può sospendere la lettura dello script. */
function js_json($value): string
{
    return json_encode($value, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Script della pagina, nell'ordine dato, con il numero della versione su disco: dopo un aggiornamento il browser non usa la copia vecchia. */
function page_scripts(string ...$files): string
{
    $out = '';
    foreach ($files as $file) {
        $version = @filemtime(__DIR__ . '/../public/assets/' . $file) ?: time();
        $out .= '<script nonce="' . Security::nonce() . '" src="assets/' . e($file) . '?v=' . $version . '"></script>' . "\n";
    }
    return $out;
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

function json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/**
 * Il corpo si prepara prima di mandare lo stato: un testo non UTF-8 o un numero
 * non finito lo lasciavano vuoto con un 200, e un solo titolo rovinato rendeva
 * illeggibile un intero elenco.
 */
function json_text(array $data): string
{
    return json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function respond_json(array $data, int $status = 200): never
{
    try {
        $text = json_text($data);
    } catch (JsonException $e) {
        error_log('OrbitalEye: risposta non codificabile in ' . ($_SERVER['SCRIPT_NAME'] ?? '?') . ': ' . $e->getMessage());
        $text = '{"error":"Il server non riesce a scrivere la risposta: i dati contengono un valore non valido."}';
        $status = 500;
    }
    http_response_code($status);
    header('Content-Type: application/json');
    echo $text;
    exit;
}

/** Data AAAA-MM-GG ricevuta da una pagina, null se manca o non esiste nel calendario. */
function iso_date(mixed $value): ?string
{
    $d = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
    return $d && $d->format('Y-m-d') === $value ? $value : null;
}

/** Miniatura di un'immagine dello storage: le griglie non scaricano gli originali (vedi Thumbnail). */
function thumb_url(string $relativePath): string
{
    return storage_url($relativePath) . '&thumb=1';
}

function storage_url(string $relativePath): string
{
    return 'media.php?path=' . urlencode($relativePath);
}

/** Formatta un timestamp memorizzato in UTC (es. i campi created_at/updated_at
 * di SQLite, popolati con datetime('now')) in formato italiano, convertito
 * all'ora di Roma (gestisce automaticamente CET/CEST). */
function format_datetime_it(?string $utcDateTime, string $format = 'd/m/Y H:i'): string
{
    if (!$utcDateTime) {
        return '—';
    }
    try {
        $dt = new DateTime($utcDateTime, new DateTimeZone('UTC'));
        $dt->setTimezone(new DateTimeZone('Europe/Rome'));
        return $dt->format($format);
    } catch (Exception $e) {
        return e($utcDateTime);
    }
}

/** Formatta una data pura (senza ora, es. capture_date: 'YYYY-MM-DD') in
 * formato italiano gg/mm/aaaa. Nessuna conversione di fuso orario: è già
 * un giorno di calendario, non un istante temporale. */
function format_date_it(?string $isoDate): string
{
    if (!$isoDate) {
        return '—';
    }
    $ts = strtotime($isoDate);
    return $ts !== false ? date('d/m/Y', $ts) : e($isoDate);
}

// Qualunque eccezione non gestita in un endpoint api/ deve arrivare al
// browser come JSON: il frontend fa sempre res.json(), e una pagina d'errore
// vuota lo lasciava senza alcun messaggio da mostrare all'analista (es. una
// violazione di chiave esterna annotando una ripresa appena eliminata in
// un'altra scheda). Il dettaglio tecnico finisce nel log, non nella risposta.
if (str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
    set_exception_handler(function (Throwable $e): void {
        error_log('OrbitalEye API: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
        }
        echo json_encode(['error' => 'Errore interno del server: operazione non completata.']);
    });
}

// Nelle pagine un errore imprevisto va nel log; a chi guarda si dice solo che
// qualcosa non va, senza percorsi del server.
elseif (PHP_SAPI !== 'cli') {
    set_exception_handler(function (Throwable $e): void {
        error_log('OrbitalEye: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        if (!headers_sent()) {
            http_response_code(500);
        }
        echo '<p>La piattaforma non è disponibile. Il motivo è nel log degli errori del server web.</p>';
    });
}

// I test (tests/run.php) forniscono la configurazione con Config::set()
// subito dopo il bootstrap: niente config.php da verificare qui.
if (!defined('ORBITALEYE_TESTS')) {
    try {
        Config::get();
    } catch (Throwable $e) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'Errore di configurazione: ' . $e->getMessage() . "\n");
            exit(1);
        }
        http_response_code(500);
        echo '<pre>Errore di configurazione: ' . htmlspecialchars($e->getMessage()) . '</pre>';
        exit;
    }
}
