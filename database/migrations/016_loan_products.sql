-- Loan products: named sets of lending terms (method, rate, limits, fees) that an application can be created under.
CREATE TABLE loan_products (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL UNIQUE,
  description TEXT,
  interest_method TEXT NOT NULL DEFAULT 'flat',
  rate_bp INTEGER NOT NULL,
  min_amount INTEGER NOT NULL DEFAULT 0,
  max_amount INTEGER NOT NULL DEFAULT 0,
  min_months INTEGER NOT NULL DEFAULT 1,
  max_months INTEGER NOT NULL DEFAULT 60,
  frequency TEXT NOT NULL DEFAULT 'monthly',
  processing_fee_bp INTEGER NOT NULL DEFAULT 0,
  application_fee INTEGER NOT NULL DEFAULT 0,
  inspection_fee INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL,
  updated_at TEXT
);
ALTER TABLE loans ADD COLUMN product_id INTEGER REFERENCES loan_products(id);
