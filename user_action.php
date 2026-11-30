<?php
require __DIR__ . '/config.php';
require_student();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: user.php'); exit; }
check_csrf();

$uid = (int)$_SESSION['uid'];
$act = $_POST['act'] ?? '';
$back = 'user.php';

/* READ the logged-in account (it may have been deleted or disabled by the admin) */
$me = rows($pdo, 'SELECT * FROM users WHERE id = ?', [$uid])[0] ?? null;
if (!$me || $me['status'] !== 'active') { session_destroy(); header('Location: login.html'); exit; }

switch ($act) {

  /* UPDATE: redeem a reward. Points are held until the admin decides. */
  case 'redeem':
    $key = $_POST['reward'] ?? '';
    if (!isset(REWARDS[$key])) go($back, 'Reward not found.', false);
    $rw = REWARDS[$key];
    $pdo->beginTransaction();
    $take = $pdo->prepare('UPDATE users SET points = points - ? WHERE id = ? AND points >= ?');
    $take->execute([$rw['cost'], $uid, $rw['cost']]);
    if (!$take->rowCount()) { $pdo->rollBack(); go($back, 'You do not have enough points yet.', false); }
    $pdo->prepare('INSERT INTO redeems (user_id, reward_id, reward, cost) VALUES (?,?,?,?)')->execute([$uid, $key, $rw['name'], $rw['cost']]);
    $pdo->commit();
    go($back, 'Requested ' . $rw['name'] . '. ' . $rw['cost'] . ' points are on hold until the admin decides.');

  /* DELETE: cancel a pending redeem request and get the points back */
  case 'cancel_redeem':
    $pdo->beginTransaction();
    $r = rows($pdo, "SELECT * FROM redeems WHERE id = ? AND user_id = ? AND status = 'pending' FOR UPDATE", [(int)($_POST['id'] ?? 0), $uid])[0] ?? null;
    if (!$r) { $pdo->rollBack(); go($back, 'Only pending requests can be cancelled.', false); }
    $pdo->prepare('UPDATE users SET points = points + ? WHERE id = ?')->execute([$r['cost'], $uid]);
    $pdo->prepare('DELETE FROM redeems WHERE id = ?')->execute([$r['id']]);
    $pdo->commit();
    go($back, 'Request cancelled. ' . $r['cost'] . ' points returned.');

  /* UPDATE: tell the admin a bin is full */
  case 'send_alert':
    $bin = $_POST['bin'] ?? '';
    if (!isset(CATS[$bin])) go($back, 'Choose a bin.', false);
    if (bin_full($pdo, $bin)) go($back, CATS[$bin]['name'] . ' bin is already reported full.', false);
    $pdo->prepare('INSERT INTO alerts (user_id, user_name, bin) VALUES (?,?,?)')->execute([$uid, $me['full_name'], $bin]);
    go($back, 'Admin alerted: ' . CATS[$bin]['name'] . ' bin is full.');

  /* DELETE: cancel your own alert while it is still open */
  case 'cancel_alert':
    $del = $pdo->prepare("DELETE FROM alerts WHERE id = ? AND user_id = ? AND status = 'open'");
    $del->execute([(int)($_POST['id'] ?? 0), $uid]);
    if (!$del->rowCount()) go($back, 'That alert was already emptied or does not exist.', false);
    go($back, 'Alert cancelled. The bin is no longer marked full.');

  /* DELETE: delete your own account (deposits and redeems go with it) */
  case 'delete_account':
    audit('account_self_deleted', 'user', $uid, ['role' => $me['role'], 'points_at_deletion' => (int)$me['points']]);
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
    session_destroy();
    header('Location: index.html');
    exit;
}

go($back, 'Unknown action.', false);
