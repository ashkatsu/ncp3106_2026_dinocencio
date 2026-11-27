<?php
require __DIR__ . '/config.php';
header('Content-Type: application/json');

function out($ok, $message, $extra = []) { echo json_encode(['ok' => $ok, 'message' => $message] + $extra); exit; }

$d = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $d['action'] ?? '';

if ($action === 'register') {
  $name = trim($d['name'] ?? ''); $rfid = trim($d['rfid'] ?? '');
  $email = strtolower(trim($d['email'] ?? '')); $pw = $d['password'] ?? '';

  if (strlen($name) < 2 || !preg_match('/^\d{10}$/', $rfid) || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pw) < 6)
    out(false, 'Please check your details and try again.');

  $dup = $pdo->prepare('SELECT 1 FROM users WHERE rfid = ? OR email = ?');
  $dup->execute([$rfid, $email]);
  if ($dup->fetch()) out(false, 'That RFID number or email is already registered.');

  $pdo->prepare('INSERT INTO users (full_name, rfid, email, password_hash) VALUES (?,?,?,?)')
      ->execute([$name, $rfid, $email, password_hash($pw, PASSWORD_DEFAULT)]);
  out(true, 'RFID registered. You can now log in and start earning EcoPoints.');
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

  if ($u['role'] === 'admin') out(true, 'Logged in. Opening the admin panel...', ['redirect' => 'index.php']);
  out(true, 'Logged in. You have ' . $u['points'] . ' EcoPoints.');
}

out(false, 'Unknown request.');