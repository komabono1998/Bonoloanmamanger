-- SMS notifications: every message is queued here first, then sent by the gateway (or only logged when no gateway is configured).
CREATE TABLE sms_outbox (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  created_at TEXT NOT NULL,
  branch_id INTEGER,
  client_id INTEGER,
  loan_id INTEGER,
  event TEXT NOT NULL,
  phone TEXT,
  message TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'Queued',
  attempts INTEGER NOT NULL DEFAULT 0,
  provider_ref TEXT,
  error TEXT,
  sent_at TEXT,
  dedupe_key TEXT UNIQUE
);
CREATE INDEX idx_sms_status ON sms_outbox(status);
