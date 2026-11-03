-- Repayments by bank or mobile money: who paid and through which network or bank, and which of the institution's accounts received the money.
ALTER TABLE payments ADD COLUMN channel TEXT;
ALTER TABLE payments ADD COLUMN payer_name TEXT;
ALTER TABLE payments ADD COLUMN payer_account TEXT;
ALTER TABLE payments ADD COLUMN account_id INTEGER REFERENCES cash_accounts(id);
