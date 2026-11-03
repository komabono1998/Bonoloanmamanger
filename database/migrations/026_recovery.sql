-- Arrears and recovery: who was contacted and how, visits, promise-to-pay outcomes, next steps, and the officer assigned to recover the loan.
ALTER TABLE collection_actions ADD COLUMN contact_person TEXT;
ALTER TABLE collection_actions ADD COLUMN guarantor_id INTEGER REFERENCES guarantors(id);
ALTER TABLE collection_actions ADD COLUMN outcome TEXT;
ALTER TABLE collection_actions ADD COLUMN visit_place TEXT;
ALTER TABLE collection_actions ADD COLUMN next_action_date TEXT;
ALTER TABLE collection_actions ADD COLUMN promise_status TEXT;
ALTER TABLE collection_actions ADD COLUMN promise_checked_at TEXT;
ALTER TABLE collection_actions ADD COLUMN baseline_payment_id INTEGER NOT NULL DEFAULT 0;
ALTER TABLE loans ADD COLUMN recovery_officer_id INTEGER REFERENCES users(id);
ALTER TABLE loans ADD COLUMN recovery_assigned_at TEXT;
UPDATE collection_actions SET promise_status = CASE WHEN promise_date IS NULL THEN NULL WHEN promise_date >= action_date THEN 'Pending' ELSE 'Broken' END WHERE type = 'Promise to Pay';
CREATE INDEX idx_ca_loan ON collection_actions(loan_id);
