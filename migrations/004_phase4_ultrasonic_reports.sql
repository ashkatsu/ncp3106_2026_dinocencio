-- 004 Phase 4: ultrasonic fill levels per compartment and full-bin reports with administrator review.
-- ADDITIVE ONLY and safe to run repeatedly (IF NOT EXISTS, INSERT IGNORE, guarded UPDATEs). Nothing is deleted or rewritten:
-- existing alerts become full-bin reports (open = pending review), their status, times and names are kept.
-- MariaDB DDL commits implicitly, so this file is NOT one transaction; while it runs the site shows "maintenance".

-- ---------- compartments: calibration (EMPTY until measured on the real bin) and the latest computed reading ----------
-- empty_distance_cm = sensor-to-bottom distance of the EMPTY compartment, full_distance_cm = distance at which it counts as
-- 100 % full. Both are entered by an administrator after measuring; a compartment without them reports "Sensor error".
ALTER TABLE compartments ADD COLUMN IF NOT EXISTS empty_distance_cm DECIMAL(6,1) NULL DEFAULT NULL;
ALTER TABLE compartments ADD COLUMN IF NOT EXISTS full_distance_cm DECIMAL(6,1) NULL DEFAULT NULL;
ALTER TABLE compartments ADD COLUMN IF NOT EXISTS fill_pct TINYINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE compartments ADD COLUMN IF NOT EXISTS distance_cm DECIMAL(6,1) NULL DEFAULT NULL;
ALTER TABLE compartments ADD COLUMN IF NOT EXISTS sensor_error VARCHAR(40) NOT NULL DEFAULT '';

-- ---------- reading history (evidence for comparing reports; pruned after 14 days by tools/housekeeping.php) ----------
CREATE TABLE IF NOT EXISTS bin_readings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  station_id INT UNSIGNED NOT NULL,
  compartment_id INT UNSIGNED NOT NULL,
  device_id INT UNSIGNED NULL DEFAULT NULL,
  source VARCHAR(30) NOT NULL,
  samples TINYINT UNSIGNED NOT NULL DEFAULT 0,
  valid_samples TINYINT UNSIGNED NOT NULL DEFAULT 0,
  distance_cm DECIMAL(6,1) NULL DEFAULT NULL,
  fill_pct TINYINT UNSIGNED NULL DEFAULT NULL,
  status VARCHAR(12) NOT NULL,
  error VARCHAR(40) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY br_comp (compartment_id, id),
  KEY br_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- full-bin reports (the existing alerts table) ----------
-- status: open (pending review) | confirmed (valid) | dismissed (incorrect / unverified, no deduction) | emptied (resolved)
--         | false_report (confirmed deliberate false report, penalty through the Phase 2 ledger) | cancelled (by the student)
-- pending_key = 'user:station:bin' while open, NULL otherwise: UNIQUE = one pending report per student and compartment.
-- sensor_* = the compartment reading at the moment the student submitted (NULL = no reading available).
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS reference VARCHAR(20) NULL DEFAULT NULL;
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS station_id INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS is_simulated TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS pending_key VARCHAR(60) NULL DEFAULT NULL;
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS sensor_status VARCHAR(12) NULL DEFAULT NULL;
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS sensor_fill_pct TINYINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS sensor_reading_at DATETIME NULL DEFAULT NULL;
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS reviewed_by INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS reviewed_at DATETIME NULL DEFAULT NULL;
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS review_note VARCHAR(255) NOT NULL DEFAULT '';
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS evidence VARCHAR(500) NOT NULL DEFAULT '';
ALTER TABLE alerts ADD COLUMN IF NOT EXISTS penalty_ledger_id BIGINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE alerts ADD UNIQUE KEY IF NOT EXISTS alerts_reference (reference);
ALTER TABLE alerts ADD UNIQUE KEY IF NOT EXISTS alerts_pending (pending_key);
ALTER TABLE alerts ADD KEY IF NOT EXISTS alerts_user (user_id, id);

-- existing rows: a stable reference, the simulated flag of the reporter, and the pending key for open ones
UPDATE alerts SET reference = CONCAT('FR-L', LPAD(id, 6, '0')) WHERE reference IS NULL;
UPDATE alerts a JOIN users u ON u.id = a.user_id SET a.is_simulated = u.is_simulated WHERE u.is_simulated = 1 AND a.is_simulated = 0;
UPDATE IGNORE alerts SET pending_key = CONCAT(user_id, ':0:', bin) WHERE status = 'open' AND pending_key IS NULL;

-- ---------- settings (percent; administrator-editable, validated in lib/ledger.php) ----------
INSERT IGNORE INTO settings (k, v) VALUES ('fill_full_percent', '90'), ('fill_release_percent', '80');
