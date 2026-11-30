<?php
/* Versioned, non-destructive database migrations (command line only).
     docker compose exec web php tools/migrate.php            apply every pending migration
     docker compose exec web php tools/migrate.php --status   show what is applied
   Rules: migrations/NNN_name.sql, applied in order, each recorded in schema_migrations. They only ADD (tables, columns, indexes)
   or widen; they never drop or delete user data. Every statement is idempotent, because MariaDB DDL commits implicitly and
   cannot be rolled back: if a run is interrupted, the migration stays "started" and the next run simply repeats it safely.
   BACK UP FIRST (docs/PHASE1_SECURITY.md). Needs MariaDB (XAMPP ships it); plain MySQL lacks ADD COLUMN IF NOT EXISTS.
     --stop-after=N   testing only: stop after N statements to simulate an interrupted run
     --to=NNN         apply migrations only up to version NNN (staged upgrades, test fixtures)
     --reapply=NNN    run an already applied migration again (roll-forward after a code rollback; every statement is idempotent)
   While a migration is 'started', the web application shows a maintenance page (config.php, schema check).
   Needs a database account that may CREATE/ALTER tables and triggers (root). If the application uses a restricted account
   (tools/create_app_db_user.php), run this tool with DB_USER/DB_PASS of the administrative account (see docs/PHASE2_POINTS.md). */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
define('SKIP_SCHEMA_CHECK', true);
/* --password-stdin [--admin-user=root]: connect as the administrative account, reading its password from the first line of
   standard input (tools/migrate.ps1 pipes it from the db container). It never appears on a command line or in an environment
   listing, and the web application keeps its restricted account. */
if (in_array('--password-stdin', $argv, true)) {
  $pw = rtrim(preg_replace('/^\xEF\xBB\xBF/', '', (string)fgets(STDIN)), "\r\n");   /* tolerate a byte-order mark from Windows pipes */
  $au = 'root'; foreach ($argv as $a) if (strncmp($a, '--admin-user=', 13) === 0) $au = substr($a, 13);
  if ($pw === '' || !preg_match('/^[A-Za-z0-9_]{1,32}$/', $au)) { echo "--password-stdin: no password on standard input (or invalid --admin-user).\n"; exit(1); }
  putenv('DB_USER=' . $au); putenv('DB_PASS=' . $pw); unset($pw);
}
require __DIR__ . '/../config.php';

$opts = getopt('', ['status', 'stop-after:', 'to:', 'password-stdin', 'admin-user:', 'reapply:']);
$root = dirname(__DIR__);
function say($s) { echo $s . PHP_EOL; }

/* split a .sql file into statements: drop "--" comment lines, split on ";" at end of line */
function sql_statements($file) {
  $lines = array_filter(file($file, FILE_IGNORE_NEW_LINES), fn($l) => !preg_match('/^\s*--/', $l));
  $out = [];
  foreach (preg_split('/;\s*(?:\r?\n|$)/', implode("\n", $lines)) as $st) { $st = trim($st); if ($st !== '') $out[] = $st; }
  return $out;
}

if (stripos((string)$pdo->query('SELECT VERSION()')->fetchColumn(), 'mariadb') === false) {
  say('This tool needs MariaDB (XAMPP and the Docker setup both use it). Aborting without changes.'); exit(1);
}

try { $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(20) NOT NULL, name VARCHAR(120) NOT NULL, checksum CHAR(64) NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'started',
  started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, finished_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (version)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); }
catch (PDOException $e) {
  say('This database account may not change the schema (error ' . ($e->errorInfo[1] ?? $e->getCode()) . '). Run migrations with the administrative account:');
  say('  Windows (Docker):  powershell -ExecutionPolicy Bypass -File tools\migrate.ps1      (reads the root password from the db container, never shown)');
  say('  Linux/macOS:       docker compose exec -T db printenv MARIADB_ROOT_PASSWORD | docker compose exec -T web php tools/migrate.php --password-stdin');
  say('  XAMPP:             php tools/migrate.php with DB_USER/DB_PASS of the administrative account set only for that command');
  exit(1);
}

$files = glob($root . '/migrations/[0-9][0-9][0-9]_*.sql'); sort($files);

if (isset($opts['status'])) {
  $have = array_column(rows($pdo, 'SELECT version, status, finished_at FROM schema_migrations'), null, 'version');
  foreach ($files as $f) { $v = substr(basename($f), 0, 3); say(sprintf('%s  %-34s %s', $v, basename($f), isset($have[$v]) ? $have[$v]['status'] . ' ' . $have[$v]['finished_at'] : 'PENDING')); }
  exit;
}

if (!$pdo->query('SELECT GET_LOCK("segbin_migrate", 0)')->fetchColumn()) { say('Another migration is running. Try again in a minute.'); exit(1); }

/* base tables (users, cards, deposits, alerts, redeems): only on a database that has none, from the original SQL files.
   Their CREATE DATABASE / USE lines are skipped, so DB_NAME decides where they go. All statements are IF NOT EXISTS. */
if (!rows($pdo, "SHOW TABLES LIKE 'users'")) {
  say('No base tables found: creating them from segbin_db.sql and segbin_update.sql.');
  foreach (['segbin_db.sql', 'segbin_update.sql'] as $base)
    foreach (sql_statements($root . '/' . $base) as $st)
      if (!preg_match('/^(CREATE DATABASE|USE)\b/i', $st)) $pdo->exec($st);
}

if (isset($opts['reapply'])) {   /* roll-forward after a code rollback (docs/PHASE2_POINTS.md): mark it started, the loop below resumes it */
  $rv = str_pad((string)(int)$opts['reapply'], 3, '0', STR_PAD_LEFT);
  $u = $pdo->prepare("UPDATE schema_migrations SET status = 'started' WHERE version = ? AND status = 'applied'"); $u->execute([$rv]);
  say($u->rowCount() ? "Migration $rv will be applied again." : "Migration $rv is not applied; nothing to re-apply.");
}
$stop = isset($opts['stop-after']) ? (int)$opts['stop-after'] : null;
$to = isset($opts['to']) ? str_pad((string)(int)$opts['to'], 3, '0', STR_PAD_LEFT) : null;
$done = 0;
foreach ($files as $f) {
  $v = substr(basename($f), 0, 3); $name = basename($f); $sum = hash_file('sha256', $f);
  if ($to !== null && strcmp($v, $to) > 0) { say("$v skipped (--to=$to)"); continue; }
  $row = rows($pdo, 'SELECT * FROM schema_migrations WHERE version = ?', [$v])[0] ?? null;
  if ($row && $row['status'] === 'applied') {
    if ($row['checksum'] !== $sum) say("WARNING: $name changed after it was applied. It was NOT re-run. Add a new migration instead.");
    else say("$v already applied");
    continue;
  }
  say(($row ? 'Resuming interrupted migration ' : 'Applying ') . $name);
  $pdo->prepare('REPLACE INTO schema_migrations (version, name, checksum, status) VALUES (?,?,?,?)')->execute([$v, $name, $sum, 'started']);
  foreach (sql_statements($f) as $st) {
    if ($stop !== null && $done >= $stop) { say("Stopped after $done statements (--stop-after). Migration $v is left 'started'."); exit(3); }
    $pdo->exec($st); $done++;
  }
  $pdo->prepare("UPDATE schema_migrations SET status = 'applied', finished_at = NOW() WHERE version = ?")->execute([$v]);
  say("$v applied");
}
$pdo->query('SELECT RELEASE_LOCK("segbin_migrate")');
say('Database is up to date.');
