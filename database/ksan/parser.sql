-- Отдельная служебная база парсера; catalog.sqlite/state.sqlite не изменяются.
PRAGMA foreign_keys=ON;
CREATE TABLE IF NOT EXISTS parser_meta (
 id INTEGER PRIMARY KEY CHECK(id=1), schema_version INTEGER NOT NULL CHECK(schema_version=1)
);
INSERT OR IGNORE INTO parser_meta(id,schema_version) VALUES(1,1);
CREATE TABLE IF NOT EXISTS parser_runs (
 id TEXT PRIMARY KEY CHECK(length(id)=32), marketplace TEXT NOT NULL, profile TEXT NOT NULL,
 module TEXT NOT NULL, step TEXT NOT NULL,
 status TEXT NOT NULL CHECK(status IN ('starting','watching','succeeded','failed','cancelled','closed')),
 target_origin TEXT NOT NULL, headless INTEGER NOT NULL CHECK(headless IN (0,1)),
 pid INTEGER NOT NULL, started_at INTEGER NOT NULL, heartbeat_at INTEGER NOT NULL, finished_at INTEGER,
 http_status INTEGER, stage TEXT, authentication TEXT NOT NULL DEFAULT 'unknown', error_code TEXT
);
CREATE INDEX IF NOT EXISTS parser_runs_recent ON parser_runs(started_at DESC);
CREATE INDEX IF NOT EXISTS parser_runs_profile ON parser_runs(marketplace,profile,started_at DESC);
