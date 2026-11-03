-- Audit trail: each entry carries a fingerprint of its content and of the entry before it, so any later tampering is detectable.
ALTER TABLE audit_logs ADD COLUMN prev_hash TEXT;
ALTER TABLE audit_logs ADD COLUMN row_hash TEXT;
-- Notifications: staff notices inside the system, and a history of e-mails sent (SMS history is in sms_outbox).
CREATE TABLE notifications (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES users(id),
  branch_id INTEGER,
  kind TEXT NOT NULL,
  title TEXT NOT NULL,
  body TEXT,
  url TEXT,
  ref_type TEXT,
  ref_id TEXT,
  dedupe TEXT,
  created_at TEXT NOT NULL,
  read_at TEXT,
  emailed_at TEXT
);
CREATE INDEX idx_notif_user ON notifications(user_id, read_at, id);
CREATE UNIQUE INDEX uq_notif_dedupe ON notifications(user_id, dedupe);
CREATE TABLE email_outbox (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  branch_id INTEGER,
  event TEXT NOT NULL,
  to_email TEXT NOT NULL,
  to_name TEXT,
  subject TEXT NOT NULL,
  body TEXT,
  client_id INTEGER,
  loan_id INTEGER,
  user_id INTEGER,
  status TEXT NOT NULL DEFAULT 'Queued',
  error TEXT,
  dedupe TEXT,
  created_at TEXT NOT NULL,
  sent_at TEXT
);
CREATE UNIQUE INDEX uq_email_dedupe ON email_outbox(dedupe);
