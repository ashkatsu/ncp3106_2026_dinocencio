<?php
/* DEVELOPMENT ONLY (APP_ENV=development): optional sample rewards and SIMULATED stock for testing with simulated accounts.
     docker compose exec web php tools/seed_dev_rewards.php
   * Adds Ballpen 50 (10), Pencil 50 (10), Notebook 100 (5), Snack 200 (5) as development-only rewards (dev_only = 1):
     only simulated accounts in development mode can see or redeem them; they never appear in production.
   * Gives the three real rewards a SIMULATED stock of 5 (sim_stock_available), only if they have no simulated stock yet.
   Real (production) stock, prices and the catalogue entries of real rewards are never touched. Safe to run again. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

if (!dev_mode()) { echo "Refused: development-only rewards can only be created when APP_ENV=development.\n"; exit(1); }
$dev = [['dev_ballpen', 'Ballpen', 50, 10], ['dev_pencil', 'Pencil', 50, 10], ['dev_notebook', 'Notebook', 100, 5], ['dev_snack', 'Snack', 200, 5]];
$res = tx(function ($pdo) use ($dev) {
  $added = 0; $sim = 0;
  foreach ($dev as $i => [$code, $name, $cost, $stock]) {
    $s = $pdo->prepare("INSERT IGNORE INTO rewards (code, name, description, cost, active, dev_only, sim_stock_available, sort) VALUES (?,?, 'Development sample reward (simulated stock).', ?, 1, 1, ?, ?)");
    $s->execute([$code, $name, $cost, $stock, 100 + $i]);
    $added += $s->rowCount();
  }
  $s = $pdo->prepare("UPDATE rewards SET sim_stock_available = 5 WHERE code IN ('kit','tumbler','voucher') AND sim_stock_available = 0 AND sim_stock_reserved = 0");
  $s->execute(); $sim = $s->rowCount();
  audit_tx('dev_rewards_seeded', 'reward', '', ['dev_rewards_added' => $added, 'simulated_stock_set' => $sim], null, 'cli');
  return [$added, $sim];
});
echo "Development rewards added: {$res[0]}. Real rewards given simulated stock: {$res[1]}. Production stock untouched.\n";
