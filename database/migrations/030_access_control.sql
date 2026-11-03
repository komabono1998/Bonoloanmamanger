-- Access control: previous passwords (so they cannot be reused) and a per-user sign-out marker (an administrator can end a user's open sessions at once).
CREATE TABLE password_history (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES users(id),
  password_hash TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX idx_pwhist_user ON password_history(user_id, id);
ALTER TABLE users ADD COLUMN session_epoch INTEGER NOT NULL DEFAULT 0;
