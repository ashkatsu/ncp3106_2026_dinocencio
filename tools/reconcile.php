<?php
/* Check that cached balances, refunds and reserved stock agree with the points ledger and the requests.
     docker compose exec web php tools/reconcile.php        read-only; exit code 0 = consistent, 1 = problems listed
     docker compose exec web php tools/reconcile.php --book-rollback-differences --reason="rolled back to WebApp 1-3 Dec"
        ROLL-FORWARD ONLY (docs/PHASE2_POINTS.md, Rollback): after code WITHOUT the ledger ran for a while, users.points may
        have changed without a ledger row. This books ONE 'adjustment' row per affected account for exactly the difference
        (cached balance - ledger sum), with balance_after = the cached balance. users.points itself is NOT changed (it already
        holds the result), so nothing is charged or paid twice. Each row is audited. Review the read-only report first. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

$o = getopt('', ['book-rollback-differences', 'reason:']);
if (isset($o['book-rollback-differences'])) {
  $reason = trim((string)($o['reason'] ?? ''));
  if (strlen($reason) < 10) { echo "Give --reason=\"...\" (at least 10 characters: when and why the code was rolled back).\n"; exit(1); }
  $n = 0;
  foreach (reconcile($pdo)['Cached balance differs from the ledger sum'] as $r) {
    $booked = tx(function ($pdo) use ($r, $reason) {
      $u = lock_user($pdo, $r['id']);
      $sum = (int)val($pdo, 'SELECT COALESCE(SUM(delta), 0) FROM points_ledger WHERE user_id = ?', [(int)$u['id']]);
      $diff = (int)$u['points'] - $sum;
      if ($diff === 0) return 0;   /* fixed meanwhile */
      $ref = 'rollfwd:' . (int)$u['id'] . ':' . sha1($reason . '|' . $sum . '|' . $u['points']);
      $pdo->prepare("INSERT INTO points_ledger (user_id, kind, delta, balance_after, ref, reason, actor_label, is_simulated) VALUES (?, 'adjustment', ?, ?, ?, ?, 'cli', ?)")
          ->execute([(int)$u['id'], $diff, (int)$u['points'], $ref, substr('Change made while the code ran without the ledger (roll-forward): ' . $reason, 0, 255), (int)$u['is_simulated']]);
      audit_tx('ledger_rollforward_booked', 'user', $u['id'], ['delta' => $diff, 'cached_balance' => (int)$u['points'], 'ledger_sum_before' => $sum, 'reason' => $reason], null, 'cli');
      return $diff;
    });
    if ($booked) { $n++; printf("booked %+d for account %d (%s)\n", $booked, $r['id'], $r['full_name']); }
  }
  echo "$n account(s) booked. Checking again:\n";
}

$bad = 0;
foreach (reconcile($pdo) as $name => $rows) {
  printf("%-55s %s\n", $name, $rows ? count($rows) . ' PROBLEM(S)' : 'OK');
  foreach (array_slice($rows, 0, 20) as $r) echo '    ' . json_encode($r) . "\n";
  $bad += count($rows);
}
$t = $pdo->query('SELECT (SELECT COUNT(*) FROM points_ledger) n, (SELECT COALESCE(SUM(delta), 0) FROM points_ledger) l, (SELECT COALESCE(SUM(points), 0) FROM users) c')->fetch();
echo "ledger rows {$t['n']}, ledger sum {$t['l']}, cached sum {$t['c']}\n";
echo $bad ? "RESULT: $bad problem(s)\n" : "RESULT: consistent\n";
exit($bad ? 1 : 0);
