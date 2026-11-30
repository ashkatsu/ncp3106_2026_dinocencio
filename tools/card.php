<?php
/* RFID card admin (command line only). Cards are rows in the `cards` table. An account is created on the login page with an
   ACTIVATION CODE (a card number alone is not enough any more).
     docker compose exec web php tools/card.php list
     docker compose exec web php tools/card.php add <uid> admin|student ["label"]   register a REAL card (uid exactly as the reader prints it)
     docker compose exec web php tools/card.php code <uid>                          issue a 7-day, single-use activation code for a card without an account
     docker compose exec web php tools/card.php remove <uid>                        only if no account uses it
   Development only (APP_ENV=development):
     docker compose exec web php tools/card.php seed-dev                            simulated cards 9000000001-4 (NOT real UIDs), with codes for the unregistered ones
     docker compose exec web php tools/card.php remove-dev                          delete simulated cards, their accounts and their simulated activity */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

$cmd = $argv[1] ?? 'list';
function say($s) { echo $s . PHP_EOL; }

if ($cmd === 'list') {
  foreach (rows($pdo, 'SELECT c.rfid, c.label, c.role, c.is_simulated, u.full_name FROM cards c LEFT JOIN users u ON u.rfid = c.rfid ORDER BY c.rfid') as $r)
    say(sprintf('%-34s %-8s %-9s %-30s %s', $r['rfid'], $r['role'], $r['is_simulated'] ? 'SIMULATED' : 'real', $r['label'], $r['full_name'] ? '-> ' . $r['full_name'] : '(not registered)'));
  exit;
}

if ($cmd === 'seed-dev') {
  if (!dev_mode()) { say('Refused: simulated cards can only be created when APP_ENV=development.'); exit(1); }
  $dev = [['9000000001', 'admin', 'DEV simulated admin card'], ['9000000002', 'student', 'DEV simulated student card 1'],
          ['9000000003', 'student', 'DEV simulated student card 2'], ['9000000004', 'student', 'DEV simulated student card 3']];
  foreach ($dev as [$u, $role, $label]) {
    $pdo->prepare('INSERT IGNORE INTO cards (rfid, label, role, is_simulated) VALUES (?,?,?,1)')->execute([$u, $label, $role]);
    if (!rows($pdo, 'SELECT 1 FROM users WHERE rfid = ?', [$u])) say("$u ($role): activation code " . pretty_code(issue_code($pdo, $u, $role, null)));
    else say("$u ($role): already has an account");
  }
  audit('dev_cards_seeded', 'card', '', [], null, 'cli');
  say('Simulated cards ready. Register each on the login page with its code. The codes are shown only now.'); exit;
}

if ($cmd === 'add') {
  $uid = normalize_uid($argv[2] ?? ''); $role = $argv[3] ?? ''; $label = $argv[4] ?? 'Segbin card';
  if (!$uid) { say('UID must be 4 to 32 letters or digits (no spaces), exactly as the reader prints it.'); exit(1); }
  if (is_dev_rfid($uid)) { say('That UID is inside the range reserved for simulated cards (' . DEV_RFID_PREFIX . '...).'); exit(1); }
  if (!in_array($role, ['admin', 'student'], true)) { say('Role must be admin or student.'); exit(1); }
  try { $pdo->prepare('INSERT INTO cards (rfid, label, role) VALUES (?,?,?)')->execute([$uid, $label, $role]); }
  catch (PDOException $e) { say('That card is already in the list.'); exit(1); }
  audit('card_added', 'card', $uid, ['role' => $role], null, 'cli');
  say("Added real card $uid as $role. Next: php tools/card.php code $uid"); exit;
}

if ($cmd === 'code') {
  $uid = normalize_uid($argv[2] ?? '') ?? '';
  $card = rows($pdo, 'SELECT * FROM cards WHERE rfid = ?', [$uid])[0] ?? null;
  if (!$card) { say('Unknown card. Add it first.'); exit(1); }
  if ($card['is_simulated'] && !dev_mode()) { say('Simulated cards are disabled outside development mode.'); exit(1); }
  if (rows($pdo, 'SELECT 1 FROM users WHERE rfid = ?', [$uid])) { say('That card already has an account.'); exit(1); }
  $code = issue_code($pdo, $uid, $card['role'], null);
  audit('code_issued', 'card', $uid, ['role' => $card['role'], 'valid_days' => code_days()], null, 'cli');
  say('Activation code for ' . $uid . ' (' . $card['role'] . '), valid ' . code_days() . ' days, single use:');
  say('  ' . pretty_code($code));
  say('It is shown only now. Give it to the card owner; they enter it on the login page (Create account).'); exit;
}

if ($cmd === 'remove') {
  $uid = normalize_uid($argv[2] ?? '') ?? '';
  if (rows($pdo, 'SELECT 1 FROM users WHERE rfid = ?', [$uid])) { say('An account already uses this card. Not removed.'); exit(1); }
  $n = $pdo->prepare('DELETE FROM cards WHERE rfid = ?'); $n->execute([$uid]);
  $pdo->prepare('UPDATE activation_codes SET revoked_at = NOW() WHERE card_uid = ? AND used_at IS NULL AND revoked_at IS NULL')->execute([$uid]);
  if ($n->rowCount()) audit('card_removed', 'card', $uid, [], null, 'cli');
  say($n->rowCount() . ' card removed.'); exit;
}

if ($cmd === 'remove-dev') {
  /* deletes ONLY simulated cards, accounts registered with them, and those accounts' deposits/alerts/redeems.
     Since Phase 2 the points ledger is append-only: once a simulated account has ledger rows it is KEPT (it can never log in or
     affect anything in production anyway). This command then refuses instead of leaving orphaned ledger rows. */
  $ledgered = (int)$pdo->query('SELECT COUNT(*) FROM points_ledger WHERE is_simulated = 1')->fetchColumn();
  if ($ledgered) { say("Refused: simulated accounts have $ledgered points-ledger row(s), which are append-only history. They are kept; in production they cannot log in and are excluded from all totals."); exit(1); }
  $ids = array_column(rows($pdo, 'SELECT id FROM users WHERE is_simulated = 1'), 'id');
  $pdo->beginTransaction();
  foreach ($ids as $id) foreach (['deposits', 'alerts', 'redeems'] as $t) $pdo->prepare("DELETE FROM $t WHERE user_id = ?")->execute([$id]);
  $pdo->exec('DELETE FROM users WHERE is_simulated = 1');
  $pdo->exec('DELETE FROM activation_codes WHERE card_uid IN (SELECT rfid FROM cards WHERE is_simulated = 1)');
  $pdo->exec('DELETE FROM cards WHERE is_simulated = 1');
  $pdo->commit();
  audit('dev_data_removed', 'user', '', ['accounts' => count($ids)], null, 'cli');
  say('Simulated cards, their accounts and simulated activity removed. Real data untouched.'); exit;
}

say('Unknown command. See the comment at the top of tools/card.php.'); exit(1);
