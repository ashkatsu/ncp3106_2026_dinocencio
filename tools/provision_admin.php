<?php
/* Securely create the FIRST administrator (or an additional one). Command line only: it cannot be run from the web.
     docker compose exec web php tools/provision_admin.php [--uid=<card number>] [--label="Admin account"]
   No password is typed here and none is hard-coded. The command prepares an admin card and prints a ONE-TIME activation code
   (valid ACTIVATION_CODE_DAYS, default 7). The new admin opens login.html, chooses "Create account", enters the code and picks
   their own name, email and password. If a physical admin card exists, pass its number with --uid; otherwise a placeholder
   number is generated and the admin simply logs in with their email.
   Lost admin password? Use tools/reset_password.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

function say($s) { echo $s . PHP_EOL; }
$o = getopt('', ['uid::', 'label::']);

try { $pdo->query('SELECT 1 FROM activation_codes LIMIT 1'); }
catch (PDOException $e) { say('Run the database migration first:  php tools/migrate.php'); exit(1); }

$have = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'")->fetchColumn();
say($have ? "Note: $have active administrator account(s) already exist. This will prepare an ADDITIONAL administrator." : 'No administrator exists yet. Preparing the first one.');

if (!empty($o['uid'])) {
  $uid = normalize_uid($o['uid']);
  if (!$uid) { say('The card number must be 4 to 32 letters or digits.'); exit(1); }
  if (is_dev_rfid($uid)) { say('That number range is reserved for simulated cards.'); exit(1); }
} else {
  $uid = 'ADM' . strtoupper(bin2hex(random_bytes(5)));   /* placeholder: admin without a physical card */
}
$label = substr((string)($o['label'] ?? 'Administrator'), 0, 60);

if (rows($pdo, 'SELECT 1 FROM users WHERE rfid = ?', [$uid])) { say('That card already has an account.'); exit(1); }
$card = rows($pdo, 'SELECT * FROM cards WHERE rfid = ?', [$uid])[0] ?? null;
if ($card && $card['role'] !== 'admin') { say('That card exists as a student card. Remove it first (tools/card.php remove) or use another number.'); exit(1); }
if (!$card) $pdo->prepare("INSERT INTO cards (rfid, label, role) VALUES (?,?, 'admin')")->execute([$uid, $label]);

$code = issue_code($pdo, $uid, 'admin', null);
audit('admin_provisioned', 'card', $uid, ['valid_days' => code_days()], null, 'cli');

say('');
say('  Admin card : ' . $uid);
say('  Activation : ' . pretty_code($code) . '   (single use, valid ' . code_days() . ' days)');
say('');
say('Next: open the login page, choose "Create account", enter this code, your name, email and a password.');
say('The code is shown only now and is not stored in readable form.');
