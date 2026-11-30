<?php
require __DIR__ . '/config.php';
header('Content-Type: application/json');

function out($ok, $message, $extra = []) { echo json_encode(['ok' => $ok, 'message' => $message] + $extra); exit; }

$d = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $d['action'] ?? '';

/* The 4 allowed cards and whether each already has an account (used by the Register tab) */
if ($action === 'cards') {
  $list = [];
  foreach (rows($pdo, 'SELECT c.rfid, c.label, c.role, (u.id IS NOT NULL) AS taken FROM cards c LEFT JOIN users u ON u.rfid = c.rfid ORDER BY c.role, c.rfid') as $r)
    $list[] = ['rfid' => $r['rfid'], 'label' => $r['label'], 'role' => $r['role'], 'taken' => (bool)$r['taken']];
  out(true, 'ok', ['cards' => $list]);
}

if ($action === 'register') {
  $name = trim($d['name'] ?? ''); $rfid = trim($d['rfid'] ?? '');
  $email = strtolower(trim($d['email'] ?? '')); $pw = $d['password'] ?? '';

  if (strlen($name) < 2 || !preg_match('/^\d{10}$/', $rfid) || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pw) < 6)
    out(false, 'Please check your details and try again.');

  /* only the 4 Segbin cards can register; the card decides if the account is admin or student */
  $card = rows($pdo, 'SELECT role FROM cards WHERE rfid = ?', [$rfid])[0] ?? null;
  if (!$card) out(false, 'That RFID is not one of the 4 Segbin cards.');

  $dup = $pdo->prepare('SELECT 1 FROM users WHERE rfid = ? OR email = ?');
  $dup->execute([$rfid, $email]);
  if ($dup->fetch()) out(false, 'That RFID number or email is already registered.');

  $pdo->prepare('INSERT INTO users (full_name, rfid, email, password_hash, role) VALUES (?,?,?,?,?)')
      ->execute([$name, $rfid, $email, password_hash($pw, PASSWORD_DEFAULT), $card['role']]);
  out(true, 'RFID registered as ' . $card['role'] . '. You can now log in and start earning EcoPoints.');
}

if ($action === 'login') {
  $id = strtolower(trim($d['id'] ?? '')); $pw = $d['password'] ?? '';
  $q = $pdo->prepare('SELECT * FROM users WHERE rfid = ? OR email = ?');
  $q->execute([$id, $id]);
  $u = $q->fetch();

  if (!$u || !password_verify($pw, $u['password_hash'])) out(false, 'Wrong RFID/email or password.');
  if ($u['status'] !== 'active') out(false, 'This account is disabled. Please contact your administrator.');

  session_regenerate_id(true);
  $_SESSION['uid'] = $u['id']; $_SESSION['role'] = $u['role']; $_SESSION['name'] = $u['full_name'];

  if ($u['role'] === 'admin') out(true, 'Logged in. Opening the admin dashboard...', ['redirect' => 'admin.php']);
  out(true, 'Logged in. You have ' . $u['points'] . ' EcoPoints.', ['redirect' => 'user.php']);
}

out(false, 'Unknown request.');
