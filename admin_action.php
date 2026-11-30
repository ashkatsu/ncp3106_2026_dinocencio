<?php
require __DIR__ . '/config.php';
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: admin.php'); exit; }
check_csrf();

$act = $_POST['act'] ?? '';
$back = 'admin.php';

switch ($act) {

  /* UPDATE: the reward can be claimed */
  case 'approve':
    $u = $pdo->prepare("UPDATE redeems SET status = 'approved', decided_at = NOW() WHERE id = ? AND status = 'pending'");
    $u->execute([(int)($_POST['id'] ?? 0)]);
    if (!$u->rowCount()) go($back, 'That request was already handled or cancelled.', false);
    audit('redeem_approved', 'redeem', (int)$_POST['id']);
    go($back, 'Request approved.');

  /* UPDATE: decline and give the points back */
  case 'decline':
    $pdo->beginTransaction();
    $r = rows($pdo, "SELECT * FROM redeems WHERE id = ? AND status = 'pending' FOR UPDATE", [(int)($_POST['id'] ?? 0)])[0] ?? null;
    if (!$r) { $pdo->rollBack(); go($back, 'That request was already handled or cancelled.', false); }
    $pdo->prepare("UPDATE redeems SET status = 'declined', decided_at = NOW() WHERE id = ?")->execute([$r['id']]);
    $pdo->prepare('UPDATE users SET points = points + ? WHERE id = ?')->execute([$r['cost'], $r['user_id']]);
    $pdo->commit();
    audit('redeem_declined', 'redeem', $r['id'], ['points_returned' => (int)$r['cost'], 'user_id' => (int)$r['user_id']]);
    go($back, 'Request declined. ' . $r['cost'] . ' points returned.');

  /* UPDATE: done emptying the trash. The bin accepts deposits again. */
  case 'empty':
    $bin = $_POST['bin'] ?? '';
    if (!isset(CATS[$bin])) go($back, 'Unknown bin.', false);
    $u = $pdo->prepare("UPDATE alerts SET status = 'emptied', emptied_at = NOW() WHERE bin = ? AND status = 'open'");
    $u->execute([$bin]);
    if (!$u->rowCount()) go($back, 'That bin is not marked full.', false);
    audit('bin_emptied', 'bin', $bin);
    go($back, CATS[$bin]['name'] . ' bin marked as emptied. It accepts deposits again.');
}

go($back, 'Unknown action.', false);
