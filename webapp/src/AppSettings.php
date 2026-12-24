<?php

final class AppSettings
{
    private const DEFAULTS = [
        'default_diff_method' => 'auto',
        'default_threshold' => '30',
        'default_use_otsu' => '0',
        'default_morph_kernel' => '3',
        'default_open_iterations' => '1',
        'default_close_iterations' => '2',
        'default_min_blob_area' => '40',
        'default_overlay_alpha' => '0.35',
        'sentinelhub_client_id' => '',
        'sentinelhub_client_secret' => '',
        'esri_api_key' => '',
        'telegram_bot_token' => '',
        'telegram_chat_id' => '',
        // Coda di revisione (vedi Publication): chat privata dove arrivano le
        // condivisioni da approvare, e indirizzo pubblico della piattaforma
        // per il link "approva" nei messaggi. Entrambi facoltativi.
        'telegram_review_chat_id' => '',
        'public_base_url' => '',
        // Avvisi degli alert (vedi AlertNotifier): vuoto = spenti. Dettaglio
        // 'full' o 'minimal' (senza nomi degli studi).
        'telegram_alert_chat_id' => '',
        'telegram_alert_detail' => 'full',
        // Chiave gratuita di NASA FIRMS, per i punti di calore delle date passate (vedi Hotspots).
        'firms_map_key' => '',
        // Fonti a tasselli personali, in JSON (vedi TileSources).
        'tile_sources' => '[]',
    ];

    public static function all(): array
    {
        $stmt = Database::get()->query('SELECT key, value FROM app_settings');
        $stored = [];
        foreach ($stmt->fetchAll() as $row) {
            $stored[$row['key']] = $row['value'];
        }
        return array_merge(self::DEFAULTS, $stored);
    }

    public static function get(string $key)
    {
        return self::all()[$key] ?? (self::DEFAULTS[$key] ?? null);
    }

    public static function set(string $key, string $value): void
    {
        $stmt = Database::get()->prepare(
            'INSERT INTO app_settings (key, value) VALUES (:k, :v)
             ON CONFLICT(key) DO UPDATE SET value = :v'
        );
        $stmt->execute([':k' => $key, ':v' => $value]);
    }

    public static function setMany(array $values): void
    {
        foreach ($values as $k => $v) {
            self::set($k, (string) $v);
        }
    }

    /**
     * Toglie da un messaggio d'errore ciò che non deve finire nel registro né
     * in un avviso Telegram: i segreti salvati e i parametri degli indirizzi,
     * che contengono chiavi e coordinate.
     */
    public static function redact(string $text): string
    {
        $s = self::all();
        foreach (['sentinelhub_client_secret', 'esri_api_key', 'telegram_bot_token', 'firms_map_key'] as $key) {
            if ($s[$key] !== '') {
                $text = str_replace([$s[$key], rawurlencode($s[$key]), urlencode($s[$key])], '***', $text);
            }
        }
        return (string) preg_replace('/\?[^\s?]*=[^\s)]*/', '?…', $text);
    }

    /**
     * Segreto da un modulo di Impostazioni. Il valore salvato non si riscrive
     * mai nella pagina, quindi un campo vuoto vuol dire "non cambiarlo"; per
     * toglierlo c'è la casella <nome>_remove.
     */
    public static function secretFromForm(string $key, array $post): string
    {
        if (($post[$key . '_remove'] ?? '') === '1') {
            return '';
        }
        $sent = trim((string) ($post[$key] ?? ''));
        return $sent !== '' ? $sent : (string) self::get($key);
    }

    /** Scrive le credenziali Sentinel Hub nel file letto dal servizio Python. */
    public static function syncSentinelHubCredentialsFile(): void
    {
        $settings = self::all();
        $dir = Config::storageRoot() . '/config';
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $payload = [
            'client_id' => $settings['sentinelhub_client_id'],
            'client_secret' => $settings['sentinelhub_client_secret'],
        ];
        file_put_contents($dir . '/sentinelhub_credentials.json', json_encode($payload));
        chmod($dir . '/sentinelhub_credentials.json', 0640);
    }

    /** Scrive l'eventuale API key Esri (opzionale) nel file letto dal servizio Python. */
    public static function syncEsriCredentialsFile(): void
    {
        $settings = self::all();
        $dir = Config::storageRoot() . '/config';
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        file_put_contents($dir . '/esri_credentials.json', json_encode(['api_key' => $settings['esri_api_key']]));
        chmod($dir . '/esri_credentials.json', 0640);
    }
}
