<?php
/* Add / edit a user (administrator). Points are NOT edited here: every balance change goes through the points ledger
   (points.php: audited adjustment with a reason). The change and its audit row are saved in one transaction. */
require __DIR__ . '/config.php';
require_admin();

$id = (int)($_GET['id'] ?? 0);
$u = ['full_name' => '', 'rfid' => '', 'email' => '', 'role' => 'student', 'status' => 'active', 'points' => 0, 'is_simulated' => 0, 'deactivated_at' => null];
if ($id) {
  $s = $pdo->prepare('SELECT * FROM users WHERE id = ?'); $s->execute([$id]);
  $u = $s->fetch() ?: exit('User not found.');
}
$old = $u;
$err = '';
$simLocked = $id && (int)$old['is_simulated'] && !dev_mode();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $name = trim($_POST['full_name'] ?? ''); $rfid = normalize_uid($_POST['rfid'] ?? '') ?? ''; $email = strtolower(trim($_POST['email'] ?? ''));
  $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'student';
  $status = ($_POST['status'] ?? '') === 'disabled' ? 'disabled' : 'active';
  $pw = (string)($_POST['password'] ?? '');
  $u = ['full_name' => $name, 'rfid' => $rfid, 'email' => $email, 'role' => $role, 'status' => $status] + $u;

  if ($simLocked) $err = 'Simulated accounts can only be changed in development mode.';
  elseif (strlen($name) < 2 || $rfid === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Check the name, RFID number (4 to 32 letters or digits), and email.';
  elseif (is_dev_rfid($rfid) && !dev_mode()) $err = 'That RFID range is reserved for simulated cards.';
  elseif (!$id && strlen($pw) < 8) $err = 'New users need a password of at least 8 characters.';
  elseif ($pw !== '' && strlen($pw) < 8) $err = 'Password must be at least 8 characters.';
  elseif ($id && $id === (int)$_SESSION['uid'] && ($role !== 'admin' || $status !== 'active')) $err = 'You cannot demote or disable your own account.';
  else {
    $dup = $pdo->prepare('SELECT 1 FROM users WHERE (rfid = ? OR email = ?) AND id <> ?'); $dup->execute([$rfid, $email, $id]);
    if ($dup->fetch()) $err = 'Another user already has that RFID or email.';
  }

  if (!$err) {
    $sim = is_dev_rfid($rfid) ? 1 : 0;
    try {
      $msg = tx(function ($pdo) use ($id, $old, $name, $rfid, $email, $role, $status, $pw, $sim) {
        /* make sure the card exists in the card list too (it stays the single list of known cards) */
        $pdo->prepare('INSERT IGNORE INTO cards (rfid, label, role, is_simulated) VALUES (?,?,?,?)')->execute([$rfid, 'Added by admin', $role, $sim]);
        if ($id) {
          /* re-activating clears the deactivation marker; disabling here is a plain (reversible) disable */
          $pdo->prepare('UPDATE users SET full_name=?, rfid=?, email=?, role=?, status=?, deactivated_at = IF(? = \'active\', NULL, deactivated_at), deactivated_by = IF(? = \'active\', NULL, deactivated_by) WHERE id=?')
              ->execute([$name, $rfid, $email, $role, $status, $status, $status, $id]);
          if ($pw !== '') $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
          $chg = [];   /* what changed (never the password itself) */
          foreach (['full_name' => $name, 'email' => $email, 'rfid' => $rfid, 'role' => $role, 'status' => $status] as $k => $v) if ((string)$old[$k] !== (string)$v) $chg[$k] = [$old[$k], $v];
          if ($pw !== '') $chg['password'] = 'changed';
          if ($chg) audit_tx('user_updated', 'user', $id, $chg);
          return 'User updated.';
        }
        $pdo->prepare('INSERT INTO users (full_name,rfid,email,role,status,password_hash,is_simulated) VALUES (?,?,?,?,?,?,?)')->execute([$name, $rfid, $email, $role, $status, password_hash($pw, PASSWORD_DEFAULT), $sim]);
        audit_tx('user_created', 'user', $pdo->lastInsertId(), ['role' => $role]);
        return 'User added. Points start at 0; use Points and penalties for an audited opening adjustment if needed.';
      });
      header('Location: index.php?msg=' . urlencode($msg)); exit;
    } catch (PDOException $e) {
      error_log('segbin: user save failed: ' . $e->getCode());
      $err = $e->getCode() === '23000' ? 'Another user already has that RFID or email.' : 'Saving failed. Nothing was changed.';
    }
  }
}
?>
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $id ? 'Edit' : 'Add' ?> user | Segbin Admin</title>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700&family=Source+Sans+3:wght@400;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="style.css">
<style>.f{max-width:480px;padding:40px 0 80px}.f h1{font-size:2rem;margin-bottom:24px}.f select{padding:13px 16px;border-radius:12px;border:1.5px solid var(--line);background:var(--white);width:100%}</style>
</head><body>
<header class="nav"><div class="wrap"><a href="index.html" class="logo"><img src="assets/logo.png" alt="Segbin"></a>
<nav class="links" style="display:flex"><a href="index.php">Back to users</a></nav></div></header>
<main class="wrap f">
  <h1><?= $id ? 'Edit user' : 'Add user' ?></h1>
  <?php if ($err): ?><p class="note" style="background:#f6dcd6;color:#8a2b19;margin-bottom:20px"><?= h($err) ?></p><?php endif; ?>
  <?php if ($id && $old['deactivated_at']): ?><p class="note" style="margin-bottom:20px">This account was deactivated on <?= h(fmt_time($old['deactivated_at'])) ?>. Its history is kept. Set the status to active to restore it.</p><?php endif; ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= csrf() ?>">
    <div class="field"><label>Full name</label><input name="full_name" value="<?= h($u['full_name']) ?>" required></div>
    <div class="field"><label>RFID number</label><input name="rfid" value="<?= h($u["rfid"]) ?>" maxlength="32" required></div>
    <div class="field"><label>Email</label><input name="email" type="email" value="<?= h($u['email']) ?>" required></div>
    <div class="field"><label>Role</label><select name="role"><?php foreach (['student','admin'] as $r): ?><option <?= $u['role']===$r?'selected':'' ?>><?= $r ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Status</label><select name="status"><?php foreach (['active','disabled'] as $r): ?><option <?= $u['status']===$r?'selected':'' ?>><?= $r ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>EcoPoints (available)</label><input value="<?= (int)$u['points'] ?>" disabled>
      <?php if ($id && $u['role'] === 'student'): ?><small>Change points only with an audited adjustment: <a href="points.php?u=<?= (int)$id ?>#adjust">Points and penalties</a>.</small><?php endif; ?></div>
    <div class="field"><label><?= $id ? 'New password (leave blank to keep the current one)' : 'Password' ?></label><input name="password" type="password" autocomplete="new-password"></div>
    <button class="btn" type="submit"<?= $simLocked ? ' disabled' : '' ?>><?= $id ? 'Save changes' : 'Add user' ?></button>
  </form>
</main></body></html>
