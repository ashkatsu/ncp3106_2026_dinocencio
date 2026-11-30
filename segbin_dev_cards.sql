-- DEVELOPMENT ONLY: simulated RFID cards for testing without the physical reader.
-- These are NOT real card UIDs. They sit in the reserved range 90000000xx (see DEV_RFID_PREFIX in config.php).
-- Real cards are added later with:  docker compose exec web php tools/card.php add <10-digit-uid> admin|student "label"
USE segbin_db;

INSERT IGNORE INTO cards (rfid, label, role) VALUES
  ('9000000001', 'DEV simulated admin card',     'admin'),
  ('9000000002', 'DEV simulated student card 1', 'student'),
  ('9000000003', 'DEV simulated student card 2', 'student'),
  ('9000000004', 'DEV simulated student card 3', 'student');
