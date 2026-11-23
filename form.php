<?php
require __DIR__ . '/config.php';
require_admin();

$id = (int)($_GET['id'] ?? 0);
$u = ['full_name'=>'','rfid'=>'','email'=>'','role'=>'student','status'=>'active','points'=>0];
if ($id) {
  $s = $pdo->prepare('SELECT * FROM users WHERE id = ?'); $s->execute([$id]);
  $u = $s->fetch() ?: exit('User not found.');
}
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $name = trim($_POST['full_name']); $rfid = trim($_POST['rfid']); $email = strtolower(trim($_POST['email']));
  $role = $_POST['role'] === 'admin' ? 'admin' : 'student';
  $status = $_POST['status'] === 'disabled' ? 'disabled' : 'active';
  $points = max(0, (int)$_POST['points']); $pw = $_POST['password'];
  $u = compact('name','rfid','email','role','status','points') + $u; $u['full_name'] = $name;

  if (strlen($name) < 2 || !preg_match('/^\d{10}$/', $rfid) || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Check the name, 10-digit RFID, and email.';
  elseif (!$id && strlen($pw) < 6) $err = 'New users need a password of at least 6 characters.';
  elseif ($pw !== '' && strlen($pw) < 6) $err = 'Password must be at least 6 characters.';
  else {
    $dup = $pdo->prepare('SELECT 1 FROM users WHERE (rfid = ? OR email = ?) AND id <> ?'); $dup->execute([$rfid, $email, $id]);
    if ($dup->fetch()) $err = 'Another user already has that RFID or email.';
  }

  if (!$err) {
    if ($id) {
      $pdo->prepare('UPDATE users SET full_name=?, rfid=?, email=?, role=?, status=?, points=? WHERE id=?')->execute([$name,$rfid,$email,$role,$status,$points,$id]);
      if ($pw !== '') $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
      $msg = 'User updated.';
    } else {
      $pdo->prepare('INSERT INTO users (full_name,rfid,email,role,status,points,password_hash) VALUES (?,?,?,?,?,?,?)')->execute([$name,$rfid,$email,$role,$status,$points,password_hash($pw, PASSWORD_DEFAULT)]);
      $msg = 'User added.';
    }
    header('Location: index.php?msg=' . urlencode($msg)); exit;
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
  <form method="post">
    <input type="hidden" name="csrf" value="<?= csrf() ?>">
    <div class="field"><label>Full name</label><input name="full_name" value="<?= h($u['full_name']) ?>" required></div>
    <div class="field"><label>RFID number</label><input name="rfid" value="<?= h($u['rfid']) ?>" maxlength="10" inputmode="numeric" required></div>
    <div class="field"><label>Email</label><input name="email" type="email" value="<?= h($u['email']) ?>" required></div>
    <div class="field"><label>Role</label><select name="role"><?php foreach (['student','admin'] as $r): ?><option <?= $u['role']===$r?'selected':'' ?>><?= $r ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Status</label><select name="status"><?php foreach (['active','disabled'] as $r): ?><option <?= $u['status']===$r?'selected':'' ?>><?= $r ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>EcoPoints</label><input name="points" type="number" min="0" value="<?= (int)$u['points'] ?>"></div>
    <div class="field"><label><?= $id ? 'New password (leave blank to keep the current one)' : 'Password' ?></label><input name="password" type="password" autocomplete="new-password"></div>
    <button class="btn" type="submit"><?= $id ? 'Save changes' : 'Add user' ?></button>
  </form>
</main></body></html>