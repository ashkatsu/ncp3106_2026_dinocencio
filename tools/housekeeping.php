<?php
/* Periodic background jobs. Command line only. Run by the "scheduler" service in docker-compose.yml every SCHEDULER_INTERVAL
   seconds (default 15), or by Windows Task Scheduler / cron on XAMPP (docs/PHASE2_POINTS.md, "Expiry processing").
     docker compose exec -T web php tools/housekeeping.php        (one run, by hand)
   Every job is idempotent and safe to run at the same time as page loads, administrator actions and another housekeeping run:
     * reward requests: overdue pending/approved requests expire and are refunded once (row lock + UNIQUE refund reference);
       an administrator's "Mark claimed" that wins the row lock first is kept, and the expiry then skips that request.
   A run that fails (database restarting, maintenance window -> exit 2) changes nothing half-way; the next run simply retries.
   Exit codes: 0 ok, 1 a job failed (logged), 2 database not ready (from config.php). */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

$failed = false;
$quiet = in_array('--quiet', $argv, true);
function hk_log($s) { echo date('Y-m-d H:i:s') . ' ' . $s . PHP_EOL; }

/* one housekeeping run at a time (several schedulers, or a manual run next to the service) */
if (!$pdo->query('SELECT GET_LOCK("segbin_housekeeping", 0)')->fetchColumn()) { if (!$quiet) hk_log('another housekeeping run is in progress'); exit(0); }

$jobs = ['reward expiry' => function () { $t = 0; do { $n = redeem_expire_due(200); $t += $n; } while ($n === 200); return $t ? "$t request(s) expired and refunded" : ''; }];
if (function_exists('disposal_housekeeping')) $jobs['disposal sessions'] = 'disposal_housekeeping';   /* Phase 3 */
if (function_exists('bin_readings_prune')) $jobs['ultrasonic readings'] = 'bin_readings_prune';         /* Phase 4: keep 14 days */

foreach ($jobs as $name => $job) {
  try { $r = $job(); if ($r !== '' && $r !== null) hk_log("$name: $r"); }
  catch (Throwable $e) { $failed = true; hk_log("$name FAILED: " . get_class($e) . ' (details in the PHP error log)'); error_log('segbin housekeeping ' . $name . ': ' . $e->getMessage()); }
}
$pdo->query('SELECT RELEASE_LOCK("segbin_housekeeping")');
exit($failed ? 1 : 0);
