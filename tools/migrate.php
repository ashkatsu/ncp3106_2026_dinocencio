<?php
/* Versioned, non-destructive database migrations (command line only).
     docker compose exec web php tools/migrate.php            apply every pending migration
     docker compose exec web php tools/migrate.php --status   show what is applied
   Rules: migrations/NNN_name.sql, applied in order, each recorded in schema_migrations. They only ADD (tables, columns, indexes)
   or widen; they never drop or delete user data. Every statement is idempotent, because MariaDB DDL commits implicitly and
   cannot be rolled back: if a run is interrupted, the migration stays "started" and the next run simply repeats it safely.
   BACK UP FIRST (docs/PHASE1_SECURITY.md). Needs MariaDB (XAMPP ships it); plain MySQL lacks ADD COLUMN IF NOT EXISTS.
     --stop-after=N   testing only: stop after N statements to simulate an interrupted run */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

$opts = getopt('', ['status', 'stop-after:']);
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

$pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(20) NOT NULL, name VARCHAR(120) NOT NULL, checksum CHAR(64) NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'started',
  started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, finished_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (version)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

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

$stop = isset($opts['stop-after']) ? (int)$opts['stop-after'] : null;
$done = 0;
foreach ($files as $f) {
  $v = substr(basename($f), 0, 3); $name = basename($f); $sum = hash_file('sha256', $f);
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
