-- ============================================================
-- Migration 002: Security & Concurrency Remediation
-- MySQL 5.7+ compatible
-- ============================================================

-- 1. Add invitation expiration and revocation support
ALTER TABLE invitations
    ADD COLUMN expires_at DATETIME NULL AFTER invited_by,
    ADD COLUMN revoked_at DATETIME DEFAULT NULL AFTER declined_at,
    ADD INDEX idx_expires (expires_at);

UPDATE invitations
SET expires_at = DATE_ADD(created_at, INTERVAL 7 DAY)
WHERE expires_at IS NULL;

ALTER TABLE invitations
    MODIFY COLUMN expires_at DATETIME NOT NULL;

-- Note: Existing plaintext invitation tokens will no longer match SHA-256 lookups;
-- mark any pre-existing unaccepted plaintext tokens as revoked so new hashed tokens are issued.
UPDATE invitations
SET revoked_at = NOW()
WHERE accepted_at IS NULL AND declined_at IS NULL AND revoked_at IS NULL;

-- 2. Enforce unique version numbers per file at the database level
ALTER TABLE file_versions
    DROP INDEX idx_file_version,
    ADD UNIQUE KEY uk_file_version (file_id, version_number);
