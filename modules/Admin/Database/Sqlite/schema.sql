-- SQLite baseline of the Admin module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE health_reports (
    id INTEGER NOT NULL DEFAULT 1,
    results TEXT NOT NULL CHECK (json_valid(results)),
    checked_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT health_reports_id_check CHECK ((id = 1))
);
