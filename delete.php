<?php
require __DIR__ . '/config.php';
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }
check_csrf();

$id = (int)($_POST['id'] ?? 0);
if ($id && $id !== (int)$_SESSION['uid']) {
  $t = rows($pdo, 'SELECT full_name, rfid, role, points FROM users WHERE id = ?', [$id])[0] ?? null;
  $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
  if ($t) audit('user_deleted', 'user', $id, ['name' => $t['full_name'], 'role' => $t['role'], 'points_at_deletion' => (int)$t['points']]);
  $msg = 'User deleted.';
} else { $msg = 'You cannot delete your own account.'; }
header('Location: index.php?msg=' . urlencode($msg));
