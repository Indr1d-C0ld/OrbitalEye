<?php
/**
 * Configurazione OrbitalEye. Copiare in config.php e adattare i valori.
 * config.php NON va versionato (contiene segreti/percorsi locali).
 */
return [
    // Radice storage condivisa con il servizio Python (stesso valore di
    // python-service/.env -> STORAGE_ROOT)
    'storage_root' => '/var/www/html/orbitaleye/storage',

    // Database SQLite dell'applicazione
    'db_path' => __DIR__ . '/../data/orbitaleye.sqlite',

    // Endpoint del microservizio Python (FastAPI)
    'python_service_url' => 'http://127.0.0.1:8077',

    // Deve combaciare con SERVICE_API_KEY nel .env del servizio Python
    'python_service_key' => 'change-me-to-a-long-random-string',

    // Nome applicazione / branding
    'app_name' => 'ORBITALEYE',

    // Timeout (secondi) per le chiamate al servizio Python (il compare con
    // allineamento + SSIM su immagini grandi può richiedere qualche secondo)
    'python_service_timeout' => 60,

    // Facoltativo: indirizzo di un server Bot API di Telegram locale
    // (https://github.com/tdlib/telegram-bot-api), che accetta file fino a
    // 2 GB. Senza, si usa l'API pubblica https://api.telegram.org.
    // 'telegram_api_base' => 'http://127.0.0.1:8081',

    // Facoltativo: lavori in background (scaricamenti, confronti, rilevamenti)
    // eseguiti insieme, 3 se non si indica altro. Gli altri aspettano in coda.
    // 'max_jobs' => 3,

    // Facoltativo: false se il database sta su un disco di rete, dove il
    // registro WAL di SQLite non funziona.
    // 'db_wal' => false,

    // Facoltativo: indirizzo HTTPS del sito. Se c'è, chi arriva in chiaro da un
    // altro computer (per esempio con l'indirizzo IP del server) viene mandato
    // lì, prima di poter scrivere la password.
    // 'https_url' => 'https://esempio.org/orbitaleye/',

    // Facoltativo: secondi per cui il browser deve usare solo HTTPS (HSTS). Vale
    // per TUTTO il dominio e per ogni porta: non attivarlo se sullo stesso nome
    // c'è un servizio in HTTP. Un anno: 31536000.
    // 'hsts_max_age' => 31536000,

    // Facoltativo: percorso del cookie di sessione. Di norma si ricava da solo
    // dall'indirizzo ('/orbitaleye/'); serve solo se un proxy lo cambia.
    // 'cookie_path' => '/orbitaleye/',
];
