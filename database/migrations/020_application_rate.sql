-- The interest rate the loan officer proposes at application (blank = the product or policy rate). The approver sees it as the starting point.
ALTER TABLE loans ADD COLUMN proposed_rate_bp INTEGER;
