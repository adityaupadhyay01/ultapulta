-- ============================================================
-- Migration 003: Rate-limit subjects (per-account login throttling)
-- MySQL 5.7+ / MariaDB 10.2+ compatible
--
-- Adds a `subject` column so limits can be keyed by something other
-- than the client IP (e.g. a hash of the login email). Existing rows
-- get subject = '' which means "keyed by IP", preserving behaviour.
-- ============================================================

ALTER TABLE rate_limits
    ADD COLUMN subject VARCHAR(64) NOT NULL DEFAULT '' AFTER ip_address,
    ADD INDEX idx_subject_action (subject, action, window_start);
