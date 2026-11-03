-- Expenses: who was paid, budgets per category / branch / month. Bank and mobile-money accounts: provider and account details.
ALTER TABLE expenses ADD COLUMN payee TEXT;
ALTER TABLE expenses ADD COLUMN over_budget INTEGER NOT NULL DEFAULT 0;
CREATE TABLE expense_budgets (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  branch_id INTEGER NOT NULL DEFAULT 0,
  category_id INTEGER NOT NULL REFERENCES expense_categories(id),
  month TEXT NOT NULL,
  amount INTEGER NOT NULL CHECK (amount >= 0),
  created_by INTEGER REFERENCES users(id),
  created_at TEXT NOT NULL,
  UNIQUE (branch_id, category_id, month)
);
ALTER TABLE cash_accounts ADD COLUMN provider TEXT;
ALTER TABLE cash_accounts ADD COLUMN account_no TEXT;
ALTER TABLE cash_accounts ADD COLUMN account_name TEXT;
ALTER TABLE cash_accounts ADD COLUMN notes TEXT;
ALTER TABLE cash_accounts ADD COLUMN created_at TEXT;
ALTER TABLE cash_movements ADD COLUMN txn_ref TEXT;
