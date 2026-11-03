-- Disbursement: insurance deducted shown on its own, who/where the money went (bank or mobile-money details), the account it came from,
-- and an explicit authorization recorded before the funds are released.
ALTER TABLE disbursements ADD COLUMN insurance_fee INTEGER NOT NULL DEFAULT 0;
ALTER TABLE disbursements ADD COLUMN channel TEXT;
ALTER TABLE disbursements ADD COLUMN payee_name TEXT;
ALTER TABLE disbursements ADD COLUMN payee_account TEXT;
ALTER TABLE disbursements ADD COLUMN account_id INTEGER REFERENCES cash_accounts(id);
UPDATE disbursements SET insurance_fee = COALESCE((SELECT l.insurance_fee FROM loans l WHERE l.id = disbursements.loan_id), 0) WHERE other_deductions > 0;
ALTER TABLE loans ADD COLUMN disb_authorized_by INTEGER REFERENCES users(id);
ALTER TABLE loans ADD COLUMN disb_authorized_at TEXT;
ALTER TABLE loans ADD COLUMN disb_authorization_note TEXT;
