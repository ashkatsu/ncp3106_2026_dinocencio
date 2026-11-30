-- 003 Phase 3: smart-bin backend. Stations, compartments, registered devices, disposal sessions (server-side state machine),
-- the hardware command queue, and the append-only evidence trail.
-- ADDITIVE ONLY and safe to run repeatedly: every statement is idempotent (IF NOT EXISTS, INSERT IGNORE). Existing tables and
-- rows are not changed except: deposits gets a nullable session_id column; settings gets new keys (existing values are kept).
-- MariaDB DDL commits implicitly, so this file is NOT one transaction; while it runs the site shows "maintenance".
-- Nothing physical is created here: stations and devices are registered by an administrator (tools/device.php, stations.php).

-- ---------- stations (one physical or simulated bin) ----------
CREATE TABLE IF NOT EXISTS stations (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(30) NOT NULL,
  name VARCHAR(100) NOT NULL,
  location VARCHAR(150) NOT NULL DEFAULT '',
  is_simulated TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  dev_availability_bypass TINYINT(1) NOT NULL DEFAULT 0,
  fault VARCHAR(255) NOT NULL DEFAULT '',
  fault_at DATETIME NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY stations_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- compartments (bio / non / rec per station) ----------
-- servo_channel is informational and EMPTY until the hardware team confirms the pin mapping.
-- availability: unknown | available | full | fault, reported by the station (Phase 4: ultrasonic), with source and time.
-- position: last lid position EVIDENCE from a sensor (open | closed | unknown). A servo acknowledgement alone never sets it.
CREATE TABLE IF NOT EXISTS compartments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  station_id INT UNSIGNED NOT NULL,
  category VARCHAR(10) NOT NULL,
  servo_channel VARCHAR(20) NULL DEFAULT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  availability VARCHAR(12) NOT NULL DEFAULT 'unknown',
  availability_source VARCHAR(30) NOT NULL DEFAULT '',
  availability_at DATETIME NULL DEFAULT NULL,
  position VARCHAR(10) NOT NULL DEFAULT 'unknown',
  position_source VARCHAR(30) NOT NULL DEFAULT '',
  position_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY compartments_station_cat (station_id, category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- registered devices ----------
-- No secret is stored: the credential is derived from the server master key (DEVICE_CRED_KEY) + device_uid + cred_version +
-- cred_salt (lib/devices.php). cred_fingerprint only lets an administrator recognise which credential is installed.
CREATE TABLE IF NOT EXISTS devices (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_uid VARCHAR(40) NOT NULL,
  name VARCHAR(100) NOT NULL,
  device_type VARCHAR(20) NOT NULL,
  station_id INT UNSIGNED NOT NULL,
  is_simulated TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL DEFAULT 'disabled',
  cred_version INT UNSIGNED NOT NULL DEFAULT 0,
  cred_salt CHAR(32) NULL DEFAULT NULL,
  cred_fingerprint CHAR(16) NULL DEFAULT NULL,
  cred_issued_at DATETIME NULL DEFAULT NULL,
  revoked_at DATETIME NULL DEFAULT NULL,
  last_seen_at DATETIME NULL DEFAULT NULL,
  last_heartbeat_at DATETIME NULL DEFAULT NULL,
  last_ip VARCHAR(45) NOT NULL DEFAULT '',
  firmware_version VARCHAR(40) NOT NULL DEFAULT '',
  boot_id VARCHAR(40) NOT NULL DEFAULT '',
  fault_status VARCHAR(255) NOT NULL DEFAULT '',
  rate_window INT UNSIGNED NOT NULL DEFAULT 0,
  rate_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY devices_uid (device_uid),
  KEY devices_station (station_id, device_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- replay protection: every signed request carries a nonce that is accepted once
CREATE TABLE IF NOT EXISTS device_nonces (
  device_id INT UNSIGNED NOT NULL,
  nonce VARCHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (device_id, nonce),
  KEY device_nonces_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- idempotency of device events: a retried event (same event_id, new nonce) gets the stored answer instead of running twice
CREATE TABLE IF NOT EXISTS device_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id INT UNSIGNED NOT NULL,
  event_id VARCHAR(64) NOT NULL,
  op VARCHAR(20) NOT NULL,
  request_hash CHAR(64) NOT NULL,
  http_status SMALLINT NULL DEFAULT NULL,
  response TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY device_events_once (device_id, event_id),
  KEY device_events_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- disposal sessions ----------
-- active_station / active_user are set while the session holds the station (every non-final state, NEEDS_REVIEW included) and
-- NULL afterwards. Their UNIQUE keys make "one active session per station" and "one active session per student" a database
-- guarantee, even for simultaneous requests.
CREATE TABLE IF NOT EXISTS disposal_sessions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  reference VARCHAR(20) NOT NULL,
  station_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  card_uid VARCHAR(32) NOT NULL,
  is_simulated TINYINT(1) NOT NULL DEFAULT 0,
  state VARCHAR(24) NOT NULL,
  active_station INT UNSIGNED NULL DEFAULT NULL,
  active_user INT UNSIGNED NULL DEFAULT NULL,
  deadline_at DATETIME NULL DEFAULT NULL,
  classify_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  label VARCHAR(190) NULL DEFAULT NULL,
  category VARCHAR(10) NULL DEFAULT NULL,
  confidence DECIMAL(5,4) NULL DEFAULT NULL,
  classification_source VARCHAR(30) NULL DEFAULT NULL,
  classified_at DATETIME NULL DEFAULT NULL,
  compartment_id INT UNSIGNED NULL DEFAULT NULL,
  availability_basis VARCHAR(60) NULL DEFAULT NULL,
  open_command_id VARCHAR(40) NULL DEFAULT NULL,
  close_command_id VARCHAR(40) NULL DEFAULT NULL,
  opened_at DATETIME NULL DEFAULT NULL,
  deposit_verified TINYINT(1) NOT NULL DEFAULT 0,
  verification_source VARCHAR(30) NULL DEFAULT NULL,
  verification_trusted TINYINT(1) NOT NULL DEFAULT 0,
  verified_at DATETIME NULL DEFAULT NULL,
  verify_event_id VARCHAR(64) NULL DEFAULT NULL,
  close_reason VARCHAR(30) NULL DEFAULT NULL,
  close_result VARCHAR(12) NULL DEFAULT NULL,
  close_position VARCHAR(10) NULL DEFAULT NULL,
  close_position_source VARCHAR(30) NULL DEFAULT NULL,
  closed_at DATETIME NULL DEFAULT NULL,
  points_awarded INT UNSIGNED NOT NULL DEFAULT 0,
  ledger_id BIGINT UNSIGNED NULL DEFAULT NULL,
  deposit_id INT UNSIGNED NULL DEFAULT NULL,
  end_reason VARCHAR(60) NULL DEFAULT NULL,
  flags VARCHAR(255) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  state_at DATETIME NOT NULL,
  ended_at DATETIME NULL DEFAULT NULL,
  reviewed_by INT UNSIGNED NULL DEFAULT NULL,
  reviewed_at DATETIME NULL DEFAULT NULL,
  review_note VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  UNIQUE KEY ds_reference (reference),
  UNIQUE KEY ds_active_station (active_station),
  UNIQUE KEY ds_active_user (active_user),
  KEY ds_station (station_id, id),
  KEY ds_user (user_id, id),
  KEY ds_state_deadline (state, deadline_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- evidence trail (append-only): transitions, taps, classifications, commands, acknowledgements, sensor and
-- verification events, faults, suspicious-activity flags and administrator reviews. No images, no video, no names.
CREATE TABLE IF NOT EXISTS disposal_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id INT UNSIGNED NULL DEFAULT NULL,
  station_id INT UNSIGNED NULL DEFAULT NULL,
  device_id INT UNSIGNED NULL DEFAULT NULL,
  actor_user_id INT UNSIGNED NULL DEFAULT NULL,
  kind VARCHAR(20) NOT NULL,
  code VARCHAR(40) NOT NULL DEFAULT '',
  from_state VARCHAR(24) NULL DEFAULT NULL,
  to_state VARCHAR(24) NULL DEFAULT NULL,
  detail TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY de_session (session_id, id),
  KEY de_station (station_id, id),
  KEY de_kind (kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- hardware command queue ----------
-- once_key = 'S<session id>:open' / 'S<session id>:close': at most ONE open and ONE close command per session (UNIQUE), so a
-- repeated classification or a retried request can never queue a second opening. Recovery commands have once_key NULL.
-- An acknowledgement (ack_result) is NOT position evidence; ack_position/ack_position_source record a sensor reading if any.
CREATE TABLE IF NOT EXISTS device_commands (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  command_id VARCHAR(40) NOT NULL,
  station_id INT UNSIGNED NOT NULL,
  session_id INT UNSIGNED NULL DEFAULT NULL,
  compartment_id INT UNSIGNED NULL DEFAULT NULL,
  action VARCHAR(10) NOT NULL,
  once_key VARCHAR(40) NULL DEFAULT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'queued',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  delivered_at DATETIME NULL DEFAULT NULL,
  delivered_to INT UNSIGNED NULL DEFAULT NULL,
  delivery_count INT UNSIGNED NOT NULL DEFAULT 0,
  acked_at DATETIME NULL DEFAULT NULL,
  ack_result VARCHAR(12) NULL DEFAULT NULL,
  ack_position VARCHAR(10) NULL DEFAULT NULL,
  ack_position_source VARCHAR(30) NULL DEFAULT NULL,
  ack_detail VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  UNIQUE KEY dc_command (command_id),
  UNIQUE KEY dc_once (once_key),
  KEY dc_station (station_id, status, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- a deposit row created by a completed session points back to it; UNIQUE = one deposit (and one earning) per session
ALTER TABLE deposits ADD COLUMN IF NOT EXISTS session_id INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE deposits ADD UNIQUE KEY IF NOT EXISTS deposits_session (session_id);

-- ---------- settings (seconds / percent; administrator-editable, validated in lib/ledger.php) ----------
INSERT IGNORE INTO settings (k, v) VALUES ('disposal_detect_seconds', '60'), ('disposal_open_seconds', '20'), ('disposal_deposit_seconds', '30'), ('disposal_close_seconds', '20'), ('classify_min_confidence', '60'), ('classify_max_attempts', '3'), ('availability_max_age_seconds', '300');

-- ---------- database-level guard: the evidence trail is append-only ----------
CREATE TRIGGER IF NOT EXISTS disposal_events_no_update BEFORE UPDATE ON disposal_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'disposal_events is append-only';
CREATE TRIGGER IF NOT EXISTS disposal_events_no_delete BEFORE DELETE ON disposal_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'disposal_events is append-only';
