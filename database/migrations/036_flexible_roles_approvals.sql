-- Flexible roles and approval rights: each role can carry an approval level, organisations can use two or three levels, and the second level has its own limits.
ALTER TABLE roles ADD COLUMN approval_level INTEGER;
ALTER TABLE roles ADD COLUMN is_custom INTEGER NOT NULL DEFAULT 0;
UPDATE roles SET approval_level = 1 WHERE role IN (SELECT role FROM role_permissions WHERE permission = 'authority.branch');
UPDATE roles SET approval_level = 3 WHERE role IN (SELECT role FROM role_permissions WHERE permission = 'authority.institution');
-- Limits of the middle level (the first level keeps using approval_limits). An empty limit means "no limit at this level".
CREATE TABLE approval_level_limits (
  category TEXT NOT NULL,
  branch_id INTEGER NOT NULL DEFAULT 0,
  level INTEGER NOT NULL,
  max_amount INTEGER,
  updated_by INTEGER,
  updated_at TEXT,
  PRIMARY KEY (category, branch_id, level)
);
