-- Serie temporali Sentinel di un'area (vedi src/AreaSeries.php): media degli
-- indici o del radar a ogni passaggio, senza scaricare immagini.
CREATE TABLE area_series (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    study_id INTEGER NOT NULL REFERENCES studies(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    -- Vertici [lon, lat] copiati dalla zona o dallo studio: una serie resta
    -- confrontabile con sé stessa anche se poi quelli cambiano.
    ring_json TEXT NOT NULL,
    sensors TEXT NOT NULL,
    date_from TEXT NOT NULL,
    -- Ultimo giorno già letto, per sensore: {"s2": "AAAA-MM-GG", ...}
    synced_json TEXT NOT NULL DEFAULT '{}',
    watch INTEGER NOT NULL DEFAULT 0,
    sensitivity TEXT NOT NULL DEFAULT 'normal',
    -- Anomalie già viste o già segnalate: si avvisa solo delle altre. NULL finché
    -- la storia non è stata letta tutta una prima volta.
    alerted_json TEXT,
    next_run_at TEXT,
    fail_count INTEGER NOT NULL DEFAULT 0,
    last_error TEXT,
    updated_at TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX idx_area_series_study ON area_series(study_id);

CREATE TABLE area_series_points (
    series_id INTEGER NOT NULL REFERENCES area_series(id) ON DELETE CASCADE,
    sensor TEXT NOT NULL,
    -- Orbita relativa per il radar (serie distinte: cambia l'angolo di vista), 0 per l'ottico.
    orbit INTEGER NOT NULL DEFAULT 0,
    date TEXT NOT NULL,
    -- Pixel letti: rapportati al massimo della serie dicono quanta area era libera da nuvole.
    valid INTEGER NOT NULL,
    values_json TEXT NOT NULL,
    PRIMARY KEY (series_id, sensor, orbit, date)
) WITHOUT ROWID;

-- Mappe dei danni dal radar (vedi src/DamageMap.php). I file stanno in results/.
CREATE TABLE damage_maps (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    study_id INTEGER NOT NULL REFERENCES studies(id) ON DELETE CASCADE,
    title TEXT NOT NULL,
    event_date TEXT NOT NULL,
    bbox_json TEXT NOT NULL,
    plan_json TEXT NOT NULL,
    stats_json TEXT NOT NULL,
    paths_json TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX idx_damage_maps_study ON damage_maps(study_id);
