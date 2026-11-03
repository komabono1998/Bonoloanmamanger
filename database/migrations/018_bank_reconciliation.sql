-- Bank and mobile-money reconciliation: uploaded statements, their lines, matches to the system's own movements, and sign-offs.
CREATE TABLE bank_statements (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  account_id INTEGER NOT NULL REFERENCES cash_accounts(id),
  filename TEXT,
  date_from TEXT,
  date_to TEXT,
  closing_balance INTEGER,
  line_count INTEGER NOT NULL DEFAULT 0,
  uploaded_by INTEGER REFERENCES users(id),
  uploaded_at TEXT NOT NULL
);
CREATE TABLE bank_statement_lines (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  statement_id INTEGER NOT NULL REFERENCES bank_statements(id),
  account_id INTEGER NOT NULL REFERENCES cash_accounts(id),
  line_date TEXT NOT NULL,
  description TEXT,
  reference TEXT,
  amount INTEGER NOT NULL,
  status TEXT NOT NULL DEFAULT 'Unmatched',
  movement_id INTEGER UNIQUE REFERENCES cash_movements(id),
  match_kind TEXT,
  note TEXT,
  resolved_by INTEGER REFERENCES users(id),
  resolved_at TEXT
);
CREATE INDEX idx_bsl_account ON bank_statement_lines(account_id, status);
CREATE TABLE bank_reconciliations (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  account_id INTEGER NOT NULL REFERENCES cash_accounts(id),
  statement_id INTEGER REFERENCES bank_statements(id),
  as_at TEXT NOT NULL,
  statement_balance INTEGER NOT NULL,
  book_balance INTEGER NOT NULL,
  unmatched_statement INTEGER NOT NULL DEFAULT 0,
  unmatched_book INTEGER NOT NULL DEFAULT 0,
  signed_by INTEGER REFERENCES users(id),
  signed_at TEXT NOT NULL,
  note TEXT
);
