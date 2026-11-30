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

  /* UPDATE: tell the admin a bin is full */
  case 'send_alert':
    $bin = $_POST['bin'] ?? '';
    if (!isset(CATS[$bin])) go($back, 'Choose a bin.', false);
    if (bin_full($pdo, $bin)) go($back, CATS[$bin]['name'] . ' bin is already reported full.', false);
    $pdo->prepare('INSERT INTO alerts (user_id, user_name, bin) VALUES (?,?,?)')->execute([$uid, $me['full_name'], $bin]);
    go($back, 'Admin alerted: ' . CATS[$bin]['name'] . ' bin is full.');

  /* cancel your own alert while it is still open (kept as a record with status 'cancelled') */
  case 'cancel_alert':
    $up = $pdo->prepare("UPDATE alerts SET status = 'cancelled', cancelled_at = NOW() WHERE id = ? AND user_id = ? AND status = 'open'");
    $up->execute([(int)($_POST['id'] ?? 0), $uid]);
    if (!$up->rowCount()) go($back, 'That alert was already emptied or does not exist.', false);
    go($back, 'Alert cancelled. The bin is no longer marked full.');

  /* Deactivate your own account. Nothing is deleted: deposits, requests, reports and points history are kept. */
  case 'delete_account':
    user_deactivate($uid, 'closed by the student', true);
    $_SESSION = [];
    session_destroy();
    header('Location: index.html');
    exit;
}

go($back, 'Unknown action.', false);
