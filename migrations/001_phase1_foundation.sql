-- 001 Phase 1: security foundation. ADDITIVE ONLY and safe to run repeatedly (every statement is idempotent).
-- MariaDB DDL commits implicitly, so this file is NOT wrapped in a transaction. If it is interrupted, run tools/migrate.php again.

-- RFID UIDs: do not assume the reader prints exactly 10 digits. Existing 10-digit values are kept as they are.
ALTER TABLE users MODIFY rfid VARCHAR(32) NOT NULL;
ALTER TABLE cards MODIFY rfid VARCHAR(32) NOT NULL;

-- Simulated data is marked explicitly instead of relying only on the 90000000 prefix.
ALTER TABLE users ADD COLUMN IF NOT EXISTS is_simulated TINYINT(1) NOT NULL DEFAULT 0 AFTER status;
UPDATE users SET is_simulated = 1 WHERE rfid LIKE '90000000%' AND is_simulated = 0;
ALTER TABLE cards ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'active';
ALTER TABLE cards ADD COLUMN IF NOT EXISTS is_simulated TINYINT(1) NOT NULL DEFAULT 0;
UPDATE cards SET is_simulated = 1 WHERE rfid LIKE '90000000%' AND is_simulated = 0;

-- Activation codes: single use, expiring, bound to one card and one role. Only a SHA-256 hash of the code is stored.
CREATE TABLE IF NOT EXISTS activation_codes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code_hash CHAR(64) NOT NULL,
  card_uid VARCHAR(32) NOT NULL,
  role VARCHAR(20) NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL DEFAULT NULL,
  used_by INT UNSIGNED NULL DEFAULT NULL,
  revoked_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY activation_codes_hash (code_hash),
  KEY activation_codes_card (card_uid, used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Audit trail of sensitive actions. Never stores passwords, codes, hashes or keys.
CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_user_id INT UNSIGNED NULL,
  actor_label VARCHAR(100) NOT NULL DEFAULT '',
  action VARCHAR(60) NOT NULL,
  target_type VARCHAR(30) NOT NULL DEFAULT '',
  target_id VARCHAR(64) NOT NULL DEFAULT '',
  detail TEXT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY audit_action (action),
  KEY audit_created (created_at),
  KEY audit_actor (actor_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Failed-attempt counters for login and registration throttling (bucket names are hashed).
CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  bucket VARCHAR(100) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY login_attempts_bucket (bucket, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
