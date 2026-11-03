-- Loan products: insurance fee, late-payment penalty, grace period, guarantor and collateral requirements, eligibility criteria,
-- and a fixed interest amount (for the "fixed interest" method).
ALTER TABLE loan_products ADD COLUMN fixed_interest INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN insurance_fee_bp INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN penalty_mode TEXT NOT NULL DEFAULT 'policy';
ALTER TABLE loan_products ADD COLUMN penalty_rate_bp INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN penalty_basis TEXT NOT NULL DEFAULT 'outstanding_principal';
ALTER TABLE loan_products ADD COLUMN penalty_grace_days INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN penalty_cap_bp INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN min_guarantors INTEGER;
ALTER TABLE loan_products ADD COLUMN collateral_rule TEXT NOT NULL DEFAULT 'policy';
ALTER TABLE loan_products ADD COLUMN min_collateral_cover_pct INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN min_age INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN max_age INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN min_income INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN max_open_loans INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN min_client_months INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loan_products ADD COLUMN block_overdue INTEGER NOT NULL DEFAULT 1;
ALTER TABLE loans ADD COLUMN insurance_fee_bp INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loans ADD COLUMN insurance_fee INTEGER NOT NULL DEFAULT 0;
