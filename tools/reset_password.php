<?php
/* Recover an account whose password is lost (command line only; requires shell access to the server, which is the trust anchor).
     docker compose exec web php tools/reset_password.php --email=<email> --yes
   Sets a new RANDOM password and prints it once. Log in with it and change it. The old password stops working immediately.
   The event is written to the audit log (without the password). */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

function say($s) { echo $s . PHP_EOL; }
$o = getopt('', ['email:', 'yes']);
$email = strtolower(trim((string)($o['email'] ?? '')));
if ($email === '' || !isset($o['yes'])) { say('Usage: php tools/reset_password.php --email=<email> --yes'); exit(1); }

$u = rows($pdo, 'SELECT id, role, status FROM users WHERE email = ?', [$email])[0] ?? null;
if (!$u) { say('No account with that email.'); exit(1); }

$pw = substr(strtr(base64_encode(random_bytes(12)), '+/=', 'abc'), 0, 16);
$pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
audit('password_reset_cli', 'user', $u['id'], ['role' => $u['role']], null, 'cli');
say('New password for ' . $email . ' (shown once): ' . $pw);
if ($u['status'] !== 'active') say('Note: this account is disabled. An administrator must re-enable it before it can log in.');
