-- Catena di custodia (vedi src/Custody.php).
--
-- custody_files: impronta SHA-256 di ogni file di una ripresa. basis dice
-- quando è stata calcolata: 'creation' al salvataggio della ripresa, 'later'
-- per le riprese già in archivio (vale da quel momento in poi, non prima).
CREATE TABLE custody_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    capture_id INTEGER NOT NULL REFERENCES captures(id) ON DELETE CASCADE,
    role TEXT NOT NULL,
    relative_path TEXT NOT NULL,
    sha256 TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    basis TEXT NOT NULL DEFAULT 'creation',
    recorded_at TEXT NOT NULL DEFAULT (datetime('now')),
    checked_at TEXT,
    check_result TEXT,
    UNIQUE (capture_id, role)
);
CREATE INDEX idx_custody_files_checked ON custody_files(checked_at);

-- custody_log: registro in sola aggiunta. Nessun vincolo verso riprese e
-- studi: le righe devono restare anche dopo la loro eliminazione. Ogni riga
-- porta l'impronta della precedente: modificarne o toglierne una si vede.
CREATE TABLE custody_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    created_at TEXT NOT NULL,
    actor TEXT NOT NULL,
    event TEXT NOT NULL,
    study_id INTEGER,
    capture_id INTEGER,
    subject TEXT,
    role TEXT,
    sha256 TEXT,
    size_bytes INTEGER,
    detail TEXT,
    prev_hash TEXT NOT NULL,
    entry_hash TEXT NOT NULL
);
CREATE INDEX idx_custody_log_capture ON custody_log(capture_id);
CREATE INDEX idx_custody_log_study ON custody_log(study_id);
