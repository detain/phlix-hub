-- migration: 060_auth_password_resets
-- Password-reset token store for the self-service recovery flow (Phase 1).
-- Finding phlix-hub-once-064: before this table the hub had no user-facing
-- forgotten-password path at all — the only secret-rotation surfaces were the
-- authenticated self-change and the ADMIN-gated reset. Rows carry the
-- SHA-256 hash of a 256-bit CSPRNG secret (the raw token is never stored,
-- never returned on the request leg, and surfaces only on the auth log
-- channel for operator hand-off while no mail transport exists); lookups
-- match on the hash, so a dump of this table mints no live credentials.
-- Single-use is enforced by the atomic consumed_at flip (same law as
-- auth_refresh_grants), expiry by expires_at (one-hour window), and the
-- KeySweeper janitor retires spent/expired rows past a grace period.
-- @copyright 2026 Joe Huss <detain@interserver.net>
-- @license   MPL-2.0
CREATE TABLE IF NOT EXISTS auth_password_resets (
    id CHAR(36) NOT NULL PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at TIMESTAMP NOT NULL,
    consumed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_apr_token_hash (token_hash),
    INDEX idx_apr_user (user_id),
    INDEX idx_apr_expires (expires_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
