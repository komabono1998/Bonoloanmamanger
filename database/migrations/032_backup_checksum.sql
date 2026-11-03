-- Backups: a fingerprint of each backup file, so a copy that was changed or damaged afterwards is detected before it is trusted.
ALTER TABLE backup_history ADD COLUMN checksum TEXT;
