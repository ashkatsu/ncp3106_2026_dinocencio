-- 002 Phase 2: points ledger, settings, reward catalogue and inventory, redemption lifecycle, account deactivation.
-- ADDITIVE ONLY and safe to run repeatedly: every statement is idempotent (IF NOT EXISTS, INSERT IGNORE, guarded UPDATEs).
-- MariaDB DDL commits implicitly, so this file is NOT one transaction. While it runs (status 'started') the web application
-- answers "maintenance" (config.php checks schema_migrations), so no user can change data half-way. If it is interrupted,
-- run tools/migrate.php again: it resumes and repeats the statements safely.
-- Existing data is never deleted or rewritten: balances, deposits, redemptions (including their names and prices) stay as they are.

-- ---------- settings (administrator-editable; values are validated in lib/ledger.php) ----------
CREATE TABLE IF NOT EXISTS settings (
  k VARCHAR(60) NOT NULL,
  v VARCHAR(255) NOT NULL DEFAULT '',
  updated_by INT UNSIGNED NULL DEFAULT NULL,
  updated_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Current point values are kept. Daily limit 0 = disabled. Penalty amounts are EMPTY = not configured (production must set them).
INSERT IGNORE INTO settings (k, v) VALUES ('points_bio', '5'), ('points_non', '3'), ('points_rec', '10'), ('daily_earn_cap', '0'), ('penalty_false_report', ''), ('penalty_disposal_cheating', ''), ('redeem_pending_days', '7'), ('redeem_claim_days', '7');

-- ---------- reward catalogue and inventory ----------
-- stock_* = real (production) inventory, entered by an administrator. sim_stock_* = simulated inventory used only by simulated
-- accounts in development mode. available = on the shelf and free; reserved = held by pending/approved requests.
CREATE TABLE IF NOT EXISTS rewards (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(30) NOT NULL,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(255) NOT NULL DEFAULT '',
  cost INT UNSIGNED NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  dev_only TINYINT(1) NOT NULL DEFAULT 0,
  stock_available INT UNSIGNED NOT NULL DEFAULT 0,
  stock_reserved INT UNSIGNED NOT NULL DEFAULT 0,
  sim_stock_available INT UNSIGNED NOT NULL DEFAULT 0,
  sim_stock_reserved INT UNSIGNED NOT NULL DEFAULT 0,
  stock_confirmed_at DATETIME NULL DEFAULT NULL,
  stock_confirmed_by INT UNSIGNED NULL DEFAULT NULL,
  sort INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY rewards_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The three existing rewards, with their existing names, descriptions and prices. Production stock starts at 0: an
-- administrator must confirm and enter the physical stock before anyone can redeem.
INSERT IGNORE INTO rewards (code, name, description, cost, sort) VALUES ('kit', 'School supplies kit', 'Notebooks, pens, and folders from the school booth.', 100, 10), ('tumbler', 'Reusable tumbler', 'An insulated bottle to cut down on single-use plastic.', 250, 20), ('voucher', 'Canteen or co-op voucher', 'Good for a meal or groceries.', 500, 30);

-- Any other reward id found in old requests becomes an INACTIVE catalogue entry, named and priced from its newest request snapshot.
INSERT IGNORE INTO rewards (code, name, cost, active, sort) SELECT r.reward_id, r.reward, r.cost, 0, 99 FROM redeems r WHERE r.id IN (SELECT MAX(x.id) FROM redeems x GROUP BY x.reward_id) AND r.reward_id NOT IN (SELECT code FROM rewards);

-- ---------- points ledger (append-only) ----------
-- delta = change of the AVAILABLE balance. users.points is a cache of SUM(delta) per user.
-- kind: opening_balance | earn | reserve | refund | penalty | adjustment | reversal. ref is UNIQUE: one business event, one row.
CREATE TABLE IF NOT EXISTS points_ledger (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  kind VARCHAR(20) NOT NULL,
  delta INT NOT NULL,
  balance_after INT UNSIGNED NOT NULL,
  requested INT NULL DEFAULT NULL,
  ref VARCHAR(100) NOT NULL,
  redeem_id INT UNSIGNED NULL DEFAULT NULL,
  deposit_id INT UNSIGNED NULL DEFAULT NULL,
  reverses_id BIGINT UNSIGNED NULL DEFAULT NULL,
  reason VARCHAR(255) NOT NULL DEFAULT '',
  actor_user_id INT UNSIGNED NULL DEFAULT NULL,
  actor_label VARCHAR(100) NOT NULL DEFAULT '',
  is_simulated TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY ledger_ref (ref),
  UNIQUE KEY ledger_reverses (reverses_id),
  KEY ledger_user (user_id, id),
  KEY ledger_kind (kind, created_at),
  KEY ledger_redeem (redeem_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Opening balances: exactly the current balance, one row per user with a nonzero balance and no ledger rows yet.
-- users.points is not changed. No earlier history is invented (old deposits stay in the deposits table).
INSERT IGNORE INTO points_ledger (user_id, kind, delta, balance_after, ref, reason, actor_label, is_simulated) SELECT u.id, 'opening_balance', u.points, u.points, CONCAT('open:', u.id), 'Balance carried over when the points ledger was introduced (migration 002)', 'migration', u.is_simulated FROM users u WHERE u.points > 0 AND NOT EXISTS (SELECT 1 FROM points_ledger l WHERE l.user_id = u.id);

-- ---------- deposits: link to the ledger row that paid for them (NULL = before the ledger) ----------
ALTER TABLE deposits ADD COLUMN IF NOT EXISTS ledger_id BIGINT UNSIGNED NULL DEFAULT NULL;

-- ---------- redemption lifecycle ----------
ALTER TABLE redeems ADD COLUMN IF NOT EXISTS reference VARCHAR(20) NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS request_key CHAR(32) NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS legacy TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS is_simulated TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS stock_held TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS stock_pool VARCHAR(4) NOT NULL DEFAULT 'real', ADD COLUMN IF NOT EXISTS expires_at DATETIME NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS approved_by INT UNSIGNED NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS claimed_at DATETIME NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS claimed_by INT UNSIGNED NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS closed_by INT UNSIGNED NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS close_reason VARCHAR(255) NOT NULL DEFAULT '', ADD COLUMN IF NOT EXISTS refunded_at DATETIME NULL DEFAULT NULL;

-- Rows that existed before this migration have no reference yet: mark them legacy FIRST (the marker survives a resumed run).
-- Their points were already taken from users.points by the old code, so they have no 'reserve' ledger row and must never be
-- charged again. They reserved no stock (stock was not tracked), so they never give stock back either.
UPDATE redeems SET legacy = 1 WHERE reference IS NULL AND legacy = 0;
UPDATE redeems r JOIN users u ON u.id = r.user_id SET r.is_simulated = u.is_simulated WHERE r.legacy = 1 AND r.reference IS NULL;
UPDATE redeems SET approved_at = decided_at WHERE legacy = 1 AND status = 'approved' AND approved_at IS NULL;
-- old 'declined' = rejected and already refunded by the old code; the status text is kept as it was
UPDATE redeems SET closed_at = decided_at WHERE legacy = 1 AND status = 'declined' AND closed_at IS NULL;
-- Old pending requests: the 7-day rule did not exist, so their clock starts now (no sudden mass expiry).
-- Old approved requests get NO automatic expiry: the reward may already have been handed out under the old system. An
-- administrator reviews them (Mark claimed, or Expire to refund).
UPDATE redeems SET expires_at = DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE legacy = 1 AND status = 'pending' AND expires_at IS NULL AND reference IS NULL;
UPDATE redeems SET reference = CONCAT('RD-L', LPAD(id, 6, '0')) WHERE reference IS NULL;
ALTER TABLE redeems ADD UNIQUE KEY IF NOT EXISTS redeems_reference (reference), ADD UNIQUE KEY IF NOT EXISTS redeems_request_key (request_key), ADD KEY IF NOT EXISTS redeems_status_exp (status, expires_at);

-- ---------- reports (alerts) are kept: a cancelled report gets a status instead of being deleted ----------
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS cancelled_at DATETIME NULL DEFAULT NULL;

-- ---------- account deactivation instead of deletion ----------
ALTER TABLE users ADD COLUMN IF NOT EXISTS deactivated_at DATETIME NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS deactivated_by INT UNSIGNED NULL DEFAULT NULL;

-- ---------- database-level guards ----------
-- The ledger and the audit log are append-only. users.points can only change through ledger_post() (which sets @segbin_ledger).
-- These protect against code paths that forget the ledger; they are not a defence against someone with direct SQL access.
CREATE TRIGGER IF NOT EXISTS points_ledger_no_update BEFORE UPDATE ON points_ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'points_ledger is append-only';
CREATE TRIGGER IF NOT EXISTS points_ledger_no_delete BEFORE DELETE ON points_ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'points_ledger is append-only';
CREATE TRIGGER IF NOT EXISTS audit_log_no_update BEFORE UPDATE ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is append-only';
CREATE TRIGGER IF NOT EXISTS audit_log_no_delete BEFORE DELETE ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is append-only';
CREATE TRIGGER IF NOT EXISTS users_points_via_ledger BEFORE UPDATE ON users FOR EACH ROW IF NEW.points <> OLD.points AND COALESCE(@segbin_ledger, 0) <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'users.points can only change through the points ledger'; END IF;
CREATE TRIGGER IF NOT EXISTS users_points_start_zero BEFORE INSERT ON users FOR EACH ROW IF NEW.points <> 0 AND COALESCE(@segbin_ledger, 0) <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'new accounts start with 0 points; use the points ledger'; END IF;
