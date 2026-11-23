<?php
require __DIR__ . '/config.php';
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }
check_csrf();

$id = (int)($_POST['id'] ?? 0);
if ($id && $id !== (int)$_SESSION['uid']) {
  $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
  $msg = 'User deleted.';
} else { $msg = 'You cannot delete your own account.'; }
header('Location: index.php?msg=' . urlencode($msg));