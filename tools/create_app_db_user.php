<?php
/* Prepare a DEDICATED, LEAST-PRIVILEGE database account for the web application (instead of root). Command line only.
   It only CREATES an account; it does not change root, the existing password, .env or any running container. Switching the
   application to the new account is a separate, manual step (docs/PHASE2_POINTS.md), so nothing breaks by surprise.
     docker compose exec web php tools/create_app_db_user.php [--user=segbin_app] [--host=%] [--rotate]
   XAMPP: php tools\create_app_db_user.php --host=localhost
   Run it with the administrative account (the current DB_USER, normally root). It prints a random password ONCE.
   Grants on DB_NAME only: SELECT, INSERT, UPDATE, DELETE (no DROP, ALTER, CREATE, TRIGGER, GRANT, FILE, no other databases).
   The ledger and the audit log stay append-only for this account too (database triggers).
   --rotate   the account exists already: set a NEW random password (the old one stops working immediately). */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

$o = getopt('', ['user::', 'host::', 'rotate']);
$user = (string)($o['user'] ?? 'segbin_app'); $host = (string)($o['host'] ?? '%');
$db = env_val('DB_NAME', 'segbin_db');
if (!preg_match('/^[a-z][a-z0-9_]{2,31}$/', $user) || !preg_match('/^[A-Za-z0-9.%_:-]{1,60}$/', $host) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $db)) { echo "Invalid --user, --host or DB_NAME.\n"; exit(1); }
if ($user === env_val('DB_USER', 'root')) { echo "Refused: that is the account this tool is running as.\n"; exit(1); }

$exists = (bool)val($pdo, 'SELECT 1 FROM mysql.user WHERE User = ? AND Host = ?', [$user, $host]);
if ($exists && !isset($o['rotate'])) { echo "The account '$user'@'$host' already exists. Nothing changed. Use --rotate to give it a new password.\n"; exit(1); }

$pw = rtrim(strtr(base64_encode(random_bytes(24)), '+/', 'Kq'), '=');   /* 32 characters, no quotes or shell characters */
$acct = $pdo->quote($user) . '@' . $pdo->quote($host);
if ($exists) $pdo->exec("ALTER USER $acct IDENTIFIED BY " . $pdo->quote($pw));
else $pdo->exec("CREATE USER $acct IDENTIFIED BY " . $pdo->quote($pw));
$pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `$db`.* TO $acct");
audit($exists ? 'db_app_user_rotated' : 'db_app_user_created', 'db', $user . '@' . $host, ['database' => $db], null, 'cli');

echo "\nDatabase account '$user'@'$host' " . ($exists ? 'got a new password' : 'created') . " with SELECT, INSERT, UPDATE, DELETE on `$db` only.\n";
echo "Password (shown once, store it only in .env):\n\n  $pw\n\n";
echo "To switch the application (see docs/PHASE2_POINTS.md, 'Dedicated database account'):\n";
echo "  Docker: add to .env   DB_APP_USER=$user   and   DB_APP_PASSWORD=<the password>   then: docker compose up -d web\n";
echo "  XAMPP:  set DB_USER=$user and DB_PASS=<the password> in .env\n";
echo "Migrations still need the administrative account (tools/migrate.php explains how).\n";
