-- Tentativi di accesso (vedi LoginGuard): rete di provenienza, esito e
-- istante (secondi Unix). Si conservano 30 giorni.
CREATE TABLE IF NOT EXISTS login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    network TEXT NOT NULL,
    ok INTEGER NOT NULL DEFAULT 0,
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_login_attempts ON login_attempts(network, id);
