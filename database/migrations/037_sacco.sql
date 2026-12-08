-- SACCO provision: members' savings and share capital. The table is append-only; a balance is the sum of its rows and a mistake is reversed by a new row.
CREATE TABLE member_transactions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  client_id INTEGER NOT NULL REFERENCES clients(id),
  branch_id INTEGER NOT NULL REFERENCES branches(id),
  account TEXT NOT NULL CHECK (account IN ('savings','shares')),
  type TEXT NOT NULL CHECK (type IN ('opening','deposit','withdrawal','reversal')),
  amount INTEGER NOT NULL CHECK (amount <> 0),
  method TEXT NOT NULL,
  reference TEXT,
  note TEXT,
  business_date TEXT NOT NULL,
  session_id INTEGER REFERENCES cashier_sessions(id),
  reverses_id INTEGER UNIQUE REFERENCES member_transactions(id),
  txn_token TEXT NOT NULL UNIQUE,
  user_id INTEGER NOT NULL REFERENCES users(id),
  created_at TEXT NOT NULL
);
CREATE INDEX ix_member_txn_client ON member_transactions(client_id, account);
CREATE INDEX ix_member_txn_day ON member_transactions(branch_id, business_date);
