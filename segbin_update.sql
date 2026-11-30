-- Tables the PHP code uses besides `users`. segbin_db.sql in the repo only creates `users`.
-- Rebuilt from the queries in the code (original segbin_update.sql was not in the repository).
-- Safe to re-run. Does NOT seed the 4 Segbin RFID cards: insert them into `cards` (see bottom).
USE segbin_db;

CREATE TABLE IF NOT EXISTS cards (
  rfid  VARCHAR(10) NOT NULL,
  label VARCHAR(60) NOT NULL DEFAULT '',
  role  VARCHAR(20) NOT NULL DEFAULT 'student',
  PRIMARY KEY (rfid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS deposits (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  item VARCHAR(190) NOT NULL,
  chosen VARCHAR(10) NOT NULL,
  actual VARCHAR(10) NOT NULL,
  status VARCHAR(20) NOT NULL,
  points INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY deposits_user (user_id),
  KEY deposits_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alerts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  user_name VARCHAR(100) NOT NULL,
  bin VARCHAR(10) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  emptied_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY alerts_bin_status (bin, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS redeems (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  reward_id VARCHAR(30) NOT NULL,
  reward VARCHAR(100) NOT NULL,
  cost INT UNSIGNED NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY redeems_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add your 4 cards (2 roles: 'admin' / 'student'), for example:
-- INSERT INTO cards (rfid, label, role) VALUES ('0000000000', 'Admin card', 'admin');
