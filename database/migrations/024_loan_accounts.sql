-- Loan accounts: an account number for every disbursed loan, restructuring / rescheduling / refinancing history, early settlement and write-off.
ALTER TABLE loans ADD COLUMN account_no TEXT;
ALTER TABLE loans ADD COLUMN schedule_from_ledger_id INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loans ADD COLUMN restructure_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loans ADD COLUMN restructured_at TEXT;
ALTER TABLE loans ADD COLUMN refinances_loan_id INTEGER REFERENCES loans(id);
ALTER TABLE loans ADD COLUMN refinanced_by_loan_id INTEGER REFERENCES loans(id);
ALTER TABLE loans ADD COLUMN write_off_date TEXT;
ALTER TABLE loans ADD COLUMN write_off_amount INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loans ADD COLUMN write_off_reason TEXT;
ALTER TABLE loans ADD COLUMN write_off_by INTEGER REFERENCES users(id);
CREATE UNIQUE INDEX ux_loans_account_no ON loans(account_no) WHERE account_no IS NOT NULL;
CREATE TABLE loan_restructurings (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  loan_id INTEGER NOT NULL REFERENCES loans(id),
  kind TEXT NOT NULL,
  effective_date TEXT NOT NULL,
  old_due TEXT,
  new_due TEXT,
  old_principal INTEGER NOT NULL DEFAULT 0,
  old_interest INTEGER NOT NULL DEFAULT 0,
  old_penalty INTEGER NOT NULL DEFAULT 0,
  new_principal INTEGER NOT NULL DEFAULT 0,
  new_interest INTEGER NOT NULL DEFAULT 0,
  old_rate_bp INTEGER,
  new_rate_bp INTEGER,
  old_method TEXT,
  new_method TEXT,
  capitalised INTEGER NOT NULL DEFAULT 0,
  reason TEXT NOT NULL,
  approved_by INTEGER REFERENCES users(id),
  created_at TEXT NOT NULL
);
CREATE INDEX idx_restruct_loan ON loan_restructurings(loan_id);
UPDATE loans SET account_no = loan_no WHERE disbursed_at IS NOT NULL AND account_no IS NULL;
