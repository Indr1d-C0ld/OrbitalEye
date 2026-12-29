-- Dispositivi collegati (vedi src/ApiToken.php): un gettone per ogni app, che si
-- può revocare da solo senza cambiare la password.
CREATE TABLE api_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    device TEXT NOT NULL,
    -- Solo l'impronta SHA-256: chi legge il database non può usare il gettone.
    token_hash TEXT NOT NULL UNIQUE,
    -- Impronta delle credenziali con cui è nato: cambiando la password decade.
    credentials TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    last_used_at INTEGER NOT NULL,
    last_network TEXT NOT NULL
);
CREATE INDEX idx_api_tokens_user ON api_tokens(user_id);
