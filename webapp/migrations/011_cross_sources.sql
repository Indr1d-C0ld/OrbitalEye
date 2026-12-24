-- Fonti incrociate di uno studio (vedi src/SourceWatch.php): cosa si sorveglia
-- da solo. Un'area per studio e per fonte.
CREATE TABLE source_watches (
    study_id INTEGER NOT NULL REFERENCES studies(id) ON DELETE CASCADE,
    -- 'aircraft' (ogni quarto d'ora) o 'hotspots' (ogni sei ore).
    kind TEXT NOT NULL,
    area_name TEXT NOT NULL,
    -- Copiato dall'area scelta: se poi quella cambia, il registro resta coerente.
    bbox_json TEXT NOT NULL,
    next_run_at TEXT,
    last_ok_at TEXT,
    fail_count INTEGER NOT NULL DEFAULT 0,
    last_error TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (study_id, kind)
) WITHOUT ROWID;

-- Registro degli aerei visti sopra l'area (vedi src/AircraftLog.php): una riga
-- per velivolo e per giorno (UTC), non una per ogni lettura.
CREATE TABLE aircraft_sightings (
    study_id INTEGER NOT NULL REFERENCES studies(id) ON DELETE CASCADE,
    date TEXT NOT NULL,
    hex TEXT NOT NULL,
    first_seen TEXT NOT NULL,
    last_seen TEXT NOT NULL,
    samples INTEGER NOT NULL DEFAULT 1,
    callsign TEXT,
    registration TEXT,
    type TEXT,
    description TEXT,
    operator TEXT,
    military INTEGER NOT NULL DEFAULT 0,
    -- Visto a terra almeno una volta, e la quota più bassa a cui è passato.
    ground INTEGER NOT NULL DEFAULT 0,
    min_altitude_m INTEGER,
    lat REAL NOT NULL,
    lon REAL NOT NULL,
    PRIMARY KEY (study_id, date, hex)
) WITHOUT ROWID;

-- Punti di calore NASA FIRMS letti per lo studio (vedi src/Hotspots.php).
CREATE TABLE hotspots (
    study_id INTEGER NOT NULL REFERENCES studies(id) ON DELETE CASCADE,
    time TEXT NOT NULL,
    satellite TEXT NOT NULL,
    lat REAL NOT NULL,
    lon REAL NOT NULL,
    frp_mw REAL,
    confidence TEXT NOT NULL,
    night INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (study_id, time, satellite, lat, lon)
) WITHOUT ROWID;

-- Navi viste dal radar Sentinel-1 (vedi src/ShipScan.php). I file stanno in results/.
CREATE TABLE ship_scans (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    study_id INTEGER NOT NULL REFERENCES studies(id) ON DELETE CASCADE,
    area_name TEXT NOT NULL,
    pass_at TEXT NOT NULL,
    bbox_json TEXT NOT NULL,
    plan_json TEXT NOT NULL,
    stats_json TEXT NOT NULL,
    ships_json TEXT NOT NULL,
    paths_json TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX idx_ship_scans_study ON ship_scans(study_id);

-- Animazioni (vedi src/Animation.php). I file stanno in results/.
CREATE TABLE animations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    study_id INTEGER NOT NULL REFERENCES studies(id) ON DELETE CASCADE,
    title TEXT NOT NULL,
    -- 'captures', 'landsat' o 'sentinel2'.
    source TEXT NOT NULL,
    info_json TEXT NOT NULL,
    paths_json TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX idx_animations_study ON animations(study_id);

-- Rapporti d'intelligence (vedi src/IntelReport.php): ciò che scrive l'analista.
-- I dati si leggono dallo studio quando il rapporto si apre; l'edizione
-- emessa è un file a sé, che non cambia più.
CREATE TABLE reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    study_id INTEGER NOT NULL REFERENCES studies(id) ON DELETE CASCADE,
    title TEXT NOT NULL,
    content_json TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX idx_reports_study ON reports(study_id);

CREATE TABLE report_issues (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    report_id INTEGER NOT NULL REFERENCES reports(id) ON DELETE CASCADE,
    number INTEGER NOT NULL,
    issued_by TEXT,
    sha256 TEXT NOT NULL,
    bytes INTEGER NOT NULL,
    paths_json TEXT NOT NULL,
    -- Riga del registro di custodia che ne ha annotato l'impronta: è quella a fare
    -- fede, perché questa si potrebbe ritoccare insieme al file.
    log_id INTEGER NOT NULL,
    checked_at TEXT,
    check_result TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (report_id, number)
);
