<?php
/* RFID card admin (command line only). Cards are rows in the `cards` table; a card becomes an account when its owner registers on the login page.
     docker compose exec web php tools/card.php list
     docker compose exec web php tools/card.php seed-dev                      simulated cards 9000000001-4 (NOT real UIDs)
     docker compose exec web php tools/card.php add <uid> <role> [label]      register a REAL card (uid = 10 digits)
     docker compose exec web php tools/card.php remove <uid>                  only if no account uses it
     docker compose exec web php tools/card.php remove-dev                    delete simulated cards, their accounts and their activity */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../config.php';

$cmd = $argv[1] ?? 'list';
function say($s) { echo $s . PHP_EOL; }

if ($cmd === 'list') {
  foreach (rows($pdo, 'SELECT c.rfid, c.label, c.role, u.full_name FROM cards c LEFT JOIN users u ON u.rfid = c.rfid ORDER BY c.rfid') as $r)
    say(sprintf('%s  %-8s %-9s %-30s %s', $r['rfid'], $r['role'], is_dev_rfid($r['rfid']) ? 'SIMULATED' : 'real', $r['label'], $r['full_name'] ? '-> ' . $r['full_name'] : '(not registered)'));
  exit;
}

if ($cmd === 'seed-dev') {
  $dev = [['9000000001', 'admin', 'DEV simulated admin card'], ['9000000002', 'student', 'DEV simulated student card 1'],
          ['9000000003', 'student', 'DEV simulated student card 2'], ['9000000004', 'student', 'DEV simulated student card 3']];
  foreach ($dev as [$u, $role, $label]) $pdo->prepare('INSERT IGNORE INTO cards (rfid, label, role) VALUES (?,?,?)')->execute([$u, $label, $role]);
  say('Simulated cards ready. Register them on the login page like real cards.'); exit;
}

if ($cmd === 'add') {
  $uid = $argv[2] ?? ''; $role = $argv[3] ?? ''; $label = $argv[4] ?? 'Segbin card';
  if (!preg_match('/^\d{10}$/', $uid)) { say('UID must be exactly 10 digits (the number the reader prints).'); exit(1); }
  if (is_dev_rfid($uid)) { say('That UID is inside the range reserved for simulated cards (' . DEV_RFID_PREFIX . '...).'); exit(1); }
  if (!in_array($role, ['admin', 'student'], true)) { say('Role must be admin or student.'); exit(1); }
  $pdo->prepare('INSERT INTO cards (rfid, label, role) VALUES (?,?,?)')->execute([$uid, $label, $role]);
  say("Added real card $uid as $role."); exit;
}

if ($cmd === 'remove') {
  $uid = $argv[2] ?? '';
  if (rows($pdo, 'SELECT 1 FROM users WHERE rfid = ?', [$uid])) { say('An account already uses this card. Not removed.'); exit(1); }
  $n = $pdo->prepare('DELETE FROM cards WHERE rfid = ?'); $n->execute([$uid]); say($n->rowCount() . ' card removed.'); exit;
}

if ($cmd === 'remove-dev') {
  /* deletes ONLY simulated cards, accounts registered with them, and those accounts' deposits/alerts/redeems */
  $ids = array_column(rows($pdo, 'SELECT id FROM users WHERE rfid LIKE ?', [DEV_RFID_PREFIX . '%']), 'id');
  $pdo->beginTransaction();
  foreach ($ids as $id) foreach (['deposits', 'alerts', 'redeems'] as $t) $pdo->prepare("DELETE FROM $t WHERE user_id = ?")->execute([$id]);
  $pdo->prepare('DELETE FROM users WHERE rfid LIKE ?')->execute([DEV_RFID_PREFIX . '%']);
  $pdo->prepare('DELETE FROM cards WHERE rfid LIKE ?')->execute([DEV_RFID_PREFIX . '%']);
  $pdo->commit();
  say('Simulated cards, their accounts and simulated activity removed. Real data untouched.'); exit;
}

say('Unknown command. See the comment at the top of tools/card.php.'); exit(1);
