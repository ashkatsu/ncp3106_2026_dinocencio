<?php
/* Expire overdue reward requests and give their points (and reserved stock) back. Command line only. Idempotent: running it
   twice, or at the same time as a page load or an administrator's "Mark claimed", never refunds twice (each request is locked
   and its refund has a UNIQUE ledger reference). Safe to schedule every few minutes.
     Docker:  docker compose exec -T web php tools/expire_redemptions.php
     XAMPP:   C:\xampp\php\php.exe C:\xampp\htdocs\<project>\tools\expire_redemptions.php
   Scheduling (Windows Task Scheduler, cron) is described in docs/PHASE2_POINTS.md. The admin dashboard and the student portal
   also run the same expiry on every page load, so nothing stays overdue for long even without a schedule. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

if (!$pdo->query('SELECT GET_LOCK("segbin_expire", 0)')->fetchColumn()) { echo "Another expiry run is in progress.\n"; exit(0); }
$total = 0;
do { $n = redeem_expire_due(200); $total += $n; } while ($n === 200);
$pdo->query('SELECT RELEASE_LOCK("segbin_expire")');
echo date('Y-m-d H:i:s') . " expired $total request(s)\n";
