-- Lavori: quando si è visto l'ultimo avanzamento (vedi Job::checkAlive). La
-- durata totale non dice se un lavoro è bloccato: una serie di anni è lunga.
ALTER TABLE jobs ADD COLUMN progress_at TEXT;

-- Pianificazioni (vedi src/ScheduleRunner.php): che cosa si è visto l'ultima
-- volta, a parte dalla ripresa. Eliminandola la pianificazione perdeva la
-- memoria e riscaricava lo stesso passaggio.
ALTER TABLE scheduled_downloads ADD COLUMN last_seen_json TEXT;
-- Chi la sta eseguendo adesso: il cron e la creazione dalla pagina non devono
-- scaricare due volte la stessa cosa.
ALTER TABLE scheduled_downloads ADD COLUMN claimed_at TEXT;

UPDATE scheduled_downloads SET last_seen_json = (
    SELECT json_object(
        's2_pass', json_extract(c.meta_json, '$.s2_pass'),
        's1_pass', json_extract(c.meta_json, '$.s1_pass'),
        'esri_imagery', json_extract(c.meta_json, '$.esri_imagery'),
        'bbox', json_extract(c.meta_json, '$.bbox'),
        'fetch_aabb', json_extract(c.meta_json, '$.fetch_aabb'),
        'capture_date', c.capture_date, 'width', c.width, 'height', c.height)
    FROM captures c WHERE c.id = scheduled_downloads.last_capture_id AND json_valid(c.meta_json)
);

-- Browser da cui si è già entrati (vedi src/KnownBrowser.php): il freno
-- globale agli accessi non li chiude fuori, neanche da una rete nuova.
CREATE TABLE known_browsers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash TEXT NOT NULL UNIQUE,
    credentials TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    last_used_at INTEGER NOT NULL
);

-- Pubblicazioni con esito incerto: Telegram può averle ricevute senza che la
-- risposta sia arrivata (vedi TelegramException::$uncertain).
ALTER TABLE publications ADD COLUMN uncertain INTEGER NOT NULL DEFAULT 0;
