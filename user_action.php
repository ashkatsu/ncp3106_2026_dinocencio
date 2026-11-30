<?php
require __DIR__ . '/config.php';
require_student();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: user.php'); exit; }
check_csrf();

$uid = (int)$_SESSION['uid'];
$act = $_POST['act'] ?? '';
$back = 'user.php';

/* READ the logged-in account (it may have been deactivated by the admin) */
$me = rows($pdo, 'SELECT * FROM users WHERE id = ?', [$uid])[0] ?? null;
if (!$me || $me['status'] !== 'active') { session_destroy(); header('Location: login.html'); exit; }

switch ($act) {

  /* Request a reward: points and one unit of stock are RESERVED in one transaction (lib/rewards.php). The reward id is the only
     thing taken from the browser; the price and stock come from the database. 'rk' makes a repeated submission harmless. */
  case 'redeem':
    try { $r = redeem_request($uid, (string)($_POST['reward'] ?? ''), $_POST['rk'] ?? ''); }
    catch (LedgerError $e) { go($back . '#rewards', $e->getMessage(), false); }
    go($back . '#rewards', 'Requested ' . $r['name'] . ' (reference ' . $r['reference'] . '). ' . $r['cost'] . ' points are reserved until the admin decides.');

  /* Cancel your own PENDING request: the points (and the reserved item) go back exactly once. The request is kept as history. */
  case 'cancel_redeem':
    try { $r = redeem_move((int)($_POST['id'] ?? 0), 'cancel', ['actor' => actor(), 'reason' => 'cancelled by the student']); }
    catch (LedgerError $e) { go($back . '#rewards', $e->getMessage(), false); }
    go($back . '#rewards', 'Request ' . $r['reference'] . ' cancelled. ' . $r['cost'] . ' points returned.');

  /* Full-bin report (Phase 4, lib/bins.php): recorded with the sensor reading of that moment; one pending report per student
     and compartment. It does not change the sensor status: the administrator reviews it. */
  case 'send_alert':
    $bin = (string)($_POST['bin'] ?? '');
    try { $r = report_submit($uid, (int)($_POST['station'] ?? 0), $bin); }
    catch (LedgerError $e) { go($back . '#alerts', $e->getMessage(), false); }
    go($back . '#alerts', 'Report ' . $r['reference'] . ' sent: ' . CATS[$bin]['name'] . ' compartment full. The admin will check it.');

  /* cancel your own report while it is still pending (kept as a record with status 'cancelled') */
  case 'cancel_alert':
    try { report_cancel($uid, (int)($_POST['id'] ?? 0)); }
    catch (LedgerError $e) { go($back . '#alerts', $e->getMessage(), false); }
    go($back . '#alerts', 'Report cancelled.');

  /* Deactivate your own account. Nothing is deleted: deposits, requests, reports and points history are kept. */
  case 'delete_account':
    user_deactivate($uid, 'closed by the student', true);
    $_SESSION = [];
    session_destroy();
    header('Location: index.html');
    exit;
}

go($back, 'Unknown action.', false);
