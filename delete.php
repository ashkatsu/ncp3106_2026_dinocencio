<?php
/* Remove a user (administrator). An account WITH history (deposits, redemptions, reports, ledger rows) is never deleted: it is
   DEACTIVATED, so every historical record and balance is kept. Only an account with no history at all is deleted. */
require __DIR__ . '/config.php';
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }
check_csrf();

$id = (int)($_POST['id'] ?? 0);
if (!$id || $id === (int)$_SESSION['uid']) go('index.php', 'You cannot remove your own account.', false);
$t = rows($pdo, 'SELECT * FROM users WHERE id = ?', [$id])[0] ?? null;
if (!$t) go('index.php', 'User not found.', false);
if ((int)$t['is_simulated'] && !dev_mode()) go('index.php', 'Simulated accounts can only be changed in development mode.', false);

try {
  if (user_has_history($pdo, $id)) {
    user_deactivate($id, 'removed by an administrator');
    go('index.php', 'User deactivated. Their history and balance are kept; they can no longer log in.');
  }
  $done = tx(function ($pdo) use ($id) {
    $u = lock_user($pdo, $id);
    if (user_has_history($pdo, $id)) return false;   /* history appeared meanwhile */
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    audit_tx('user_deleted', 'user', $id, ['role' => $u['role'], 'reason' => 'no history']);
    return true;
  });
  if (!$done) { user_deactivate($id, 'removed by an administrator'); go('index.php', 'User deactivated (history found).'); }
  go('index.php', 'User deleted (the account had no history).');
} catch (LedgerError $e) { go('index.php', $e->getMessage(), false); }
