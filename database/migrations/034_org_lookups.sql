-- Lookups of "which organisation am I in" by e-mail on the sign-in page, kept to rate-limit them.
CREATE TABLE org_lookups (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ip TEXT NOT NULL,
  at TEXT NOT NULL
);
CREATE INDEX idx_org_lookups ON org_lookups(ip, at);
