-- End of Day: a log of every step that was run, officers' confirmation of the day's repayment records, and when the daily report was generated.
CREATE TABLE eod_run_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  branch_id INTEGER NOT NULL REFERENCES branches(id),
  business_date TEXT NOT NULL,
  phase TEXT NOT NULL,
  status TEXT NOT NULL,
  message TEXT,
  user_id INTEGER REFERENCES users(id),
  started_at TEXT NOT NULL,
  finished_at TEXT,
  duration_ms INTEGER
);
CREATE INDEX idx_eodlog_day ON eod_run_log(branch_id, business_date);
CREATE TABLE eod_verifications (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  branch_id INTEGER NOT NULL REFERENCES branches(id),
  business_date TEXT NOT NULL,
  user_id INTEGER NOT NULL REFERENCES users(id),
  payments_count INTEGER NOT NULL DEFAULT 0,
  payments_total INTEGER NOT NULL DEFAULT 0,
  note TEXT,
  verified_at TEXT NOT NULL,
  UNIQUE (branch_id, business_date, user_id)
);
ALTER TABLE eod_records ADD COLUMN report_generated_at TEXT;
