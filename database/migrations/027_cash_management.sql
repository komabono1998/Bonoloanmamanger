-- Cash management: transfers between accounts and branches that need authorization, and cashier assignment to a business day.
CREATE TABLE cash_transfer_requests (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  from_account_id INTEGER NOT NULL REFERENCES cash_accounts(id),
  to_account_id INTEGER NOT NULL REFERENCES cash_accounts(id),
  amount INTEGER NOT NULL,
  reason TEXT NOT NULL,
  reference TEXT,
  status TEXT NOT NULL DEFAULT 'Pending',
  required_authority TEXT NOT NULL DEFAULT 'Branch Manager',
  requested_by INTEGER NOT NULL REFERENCES users(id),
  requested_at TEXT NOT NULL,
  decided_by INTEGER REFERENCES users(id),
  decided_at TEXT,
  decision_note TEXT
);
CREATE INDEX idx_ctr_status ON cash_transfer_requests(status);
CREATE TABLE cashier_assignments (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  branch_id INTEGER NOT NULL REFERENCES branches(id),
  user_id INTEGER NOT NULL REFERENCES users(id),
  business_date TEXT NOT NULL,
  till_label TEXT,
  float_amount INTEGER NOT NULL DEFAULT 0,
  status TEXT NOT NULL DEFAULT 'Assigned',
  session_id INTEGER REFERENCES cashier_sessions(id),
  assigned_by INTEGER NOT NULL REFERENCES users(id),
  assigned_at TEXT NOT NULL,
  note TEXT,
  UNIQUE (branch_id, user_id, business_date)
);
