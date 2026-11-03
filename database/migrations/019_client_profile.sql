-- Fuller client profile: next of kin, emergency contact, category, income source and the four client states
-- (Active, Inactive, Blacklisted, Closed). "status" keeps its coarse value so every existing rule still works;
-- "client_status" carries the exact state the user sees.
ALTER TABLE clients ADD COLUMN client_status TEXT;
ALTER TABLE clients ADD COLUMN category TEXT;
ALTER TABLE clients ADD COLUMN email TEXT;
ALTER TABLE clients ADD COLUMN marital_status TEXT;
ALTER TABLE clients ADD COLUMN residence_type TEXT;
ALTER TABLE clients ADD COLUMN employment_type TEXT;
ALTER TABLE clients ADD COLUMN income_source TEXT;
ALTER TABLE clients ADD COLUMN kin_name TEXT;
ALTER TABLE clients ADD COLUMN kin_relationship TEXT;
ALTER TABLE clients ADD COLUMN kin_phone TEXT;
ALTER TABLE clients ADD COLUMN kin_address TEXT;
ALTER TABLE clients ADD COLUMN emergency_name TEXT;
ALTER TABLE clients ADD COLUMN emergency_relationship TEXT;
ALTER TABLE clients ADD COLUMN emergency_phone TEXT;
UPDATE clients SET client_status = CASE status WHEN 'Archived' THEN 'Inactive' ELSE status END;
