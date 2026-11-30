<?php
/* Administrator actions on reward requests and bins. Every state change goes through redeem_move() (lib/rewards.php), which
   checks the allowed transition on the server, locks the request, refunds at most once and writes the audit row in the same
   transaction. */
require __DIR__ . '/config.php';
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: admin.php'); exit; }
check_csrf();

$act = $_POST['act'] ?? '';
$back = 'admin.php#redeems';
$id = (int)($_POST['id'] ?? 0);
$moves = ['approve' => 'approve', 'decline' => 'reject', 'reject' => 'reject', 'claim' => 'claim', 'cancel' => 'cancel', 'expire' => 'expire'];

if (isset($moves[$act])) {
  try {
    $r = redeem_move($id, $moves[$act], ['actor' => actor(), 'reason' => $_POST['reason'] ?? '', 'legacy_not_handed_out' => ($_POST['legacy_not_handed_out'] ?? '') === '1']);
  } catch (LedgerError $e) { go($back, $e->getMessage(), false); }
  $msg = [
    'approved'  => 'Request ' . $r['reference'] . ' approved. The student can now claim ' . $r['reward'] . '.',
    'claimed'   => 'Request ' . $r['reference'] . ' marked as claimed (' . $r['reward'] . ' handed out).',
    'rejected'  => 'Request ' . $r['reference'] . ' rejected. ' . $r['cost'] . ' points returned.',
    'cancelled' => 'Request ' . $r['reference'] . ' cancelled. ' . $r['cost'] . ' points returned.',
    'expired'   => 'Request ' . $r['reference'] . ' expired. ' . $r['cost'] . ' points returned.',
  ][$r['to']];
  go($back, $msg);
}

switch ($act) {
  /* run the expiry job now (it also runs from tools/expire_redemptions.php and on page loads) */
  case 'expire_due':
    go($back, redeem_expire_due(500) . ' overdue request(s) expired and refunded.');

  /* UPDATE: done emptying the trash. The bin accepts deposits again. */
  case 'empty':
    $bin = $_POST['bin'] ?? '';
    if (!isset(CATS[$bin])) go('admin.php', 'Unknown bin.', false);
    $n = tx(function ($pdo) use ($bin) {
      $u = $pdo->prepare("UPDATE alerts SET status = 'emptied', emptied_at = NOW() WHERE bin = ? AND status = 'open'");
      $u->execute([$bin]);
      if ($u->rowCount()) audit_tx('bin_emptied', 'bin', $bin);
      return $u->rowCount();
    });
    if (!$n) go('admin.php', 'That bin is not marked full.', false);
    go('admin.php', CATS[$bin]['name'] . ' bin marked as emptied. It accepts deposits again.');
}

go('admin.php', 'Unknown action.', false);
