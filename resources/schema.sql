CREATE TABLE IF NOT EXISTS articles (
    id INTEGER PRIMARY KEY,
    source TEXT NOT NULL,
    external_id TEXT NOT NULL,
    slug TEXT NOT NULL,
    title TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    document TEXT NOT NULL,
    original TEXT NOT NULL,
    visible INTEGER NOT NULL,
    UNIQUE (source, external_id)
);
CREATE UNIQUE INDEX IF NOT EXISTS active_slug ON articles(slug) WHERE visible = 1;
CREATE INDEX IF NOT EXISTS latest ON articles(visible, updated_at DESC, id DESC);
CREATE TABLE IF NOT EXISTS sync_log (
    source TEXT PRIMARY KEY,
    synced_at TEXT NOT NULL
);
