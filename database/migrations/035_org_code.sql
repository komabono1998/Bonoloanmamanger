-- Every organisation has one unique, permanent organisation code (like EMG-7KQ3). It is what staff type to sign in, on any device.
ALTER TABLE tenants ADD COLUMN org_code TEXT;
CREATE UNIQUE INDEX uq_tenants_org_code ON tenants(org_code);
