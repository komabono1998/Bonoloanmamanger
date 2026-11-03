-- Guarantor profile and consent record; collateral valuation history.
ALTER TABLE guarantors ADD COLUMN email TEXT;
ALTER TABLE guarantors ADD COLUMN occupation TEXT;
ALTER TABLE guarantors ADD COLUMN employer TEXT;
ALTER TABLE guarantors ADD COLUMN monthly_income INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_guarantors ADD COLUMN relationship TEXT;
ALTER TABLE loan_guarantors ADD COLUMN consent_date TEXT;
ALTER TABLE loan_guarantors ADD COLUMN consent_method TEXT;
ALTER TABLE loan_guarantors ADD COLUMN consent_note TEXT;
ALTER TABLE loan_guarantors ADD COLUMN consent_by INTEGER;
UPDATE loan_guarantors SET consent_date = COALESCE(guarantee_date, substr(created_at, 1, 10)), consent_method = 'Signed declaration' WHERE declaration_accepted = 1;
ALTER TABLE securities ADD COLUMN forced_sale_value INTEGER NOT NULL DEFAULT 0;
CREATE TABLE security_valuations (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  security_id INTEGER NOT NULL REFERENCES securities(id),
  valued_on TEXT NOT NULL,
  market_value INTEGER NOT NULL,
  forced_sale_value INTEGER NOT NULL DEFAULT 0,
  kind TEXT NOT NULL DEFAULT 'Estimate',
  valuer TEXT,
  note TEXT,
  valued_by INTEGER REFERENCES users(id),
  created_at TEXT NOT NULL
);
CREATE INDEX idx_secval_security ON security_valuations(security_id);
INSERT INTO security_valuations (security_id, valued_on, market_value, forced_sale_value, kind, note, valued_by, created_at)
  SELECT id, COALESCE(valuation_date, substr(created_at, 1, 10)), est_value, 0, 'Estimate', 'Value recorded at registration', created_by, created_at FROM securities WHERE est_value > 0;
