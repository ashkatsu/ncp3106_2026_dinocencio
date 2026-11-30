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

  /* Done emptying (Phase 4): the compartment's open and confirmed reports are resolved. Whether it opens again is decided by
     the next valid sensor reading, not by this button. */
  case 'empty':
    $bin = (string)($_POST['bin'] ?? '');
    try { $n = bin_emptied($bin, (string)($_POST['station'] ?? '')); }
    catch (LedgerError $e) { go('admin.php#alerts', $e->getMessage(), false); }
    go('admin.php#alerts', CATS[$bin]['name'] . ' compartment marked as emptied (' . $n . ' report(s) resolved). It opens again once the sensor reads it below ' . (int)setting_int('fill_release_percent') . '%.');

  /* Full-bin report decisions (lib/bins.php report_review): confirm, dismiss, resolve, or confirm a deliberate false report
     (penalty through the Phase 2 ledger, same transaction, audited). */
  case 'report':
    try {
      $r = report_review(actor()['id'], $id, (string)($_POST['decision'] ?? ''), [
        'note' => $_POST['note'] ?? '', 'reason_code' => $_POST['reason_code'] ?? '', 'evidence' => $_POST['evidence'] ?? '',
        'confirmed' => ($_POST['confirmed'] ?? '') === '1', 'checked' => ($_POST['checked'] ?? '') === '1']);
    } catch (LedgerError $e) { go('admin.php#alerts', $e->getMessage(), false); }
    go('admin.php#alerts', 'Report ' . $r['reference'] . ': ' . REPORT_STATES[$r['to']][0] . '.' . ($r['penalty'] ? ' Penalty: requested ' . $r['penalty']['requested'] . ', deducted ' . $r['penalty']['actual'] . ' (capped at the balance). New balance: ' . $r['penalty']['balance'] . '.' : ' No points were deducted.'));
}

go('admin.php', 'Unknown action.', false);
