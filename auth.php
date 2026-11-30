<?php
require __DIR__ . '/config.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

function out($ok, $message, $extra = [], $status = 200) { http_response_code($status); echo json_encode(['ok' => $ok, 'message' => $message] + $extra); exit; }

$d = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $d['action'] ?? '';

/* Registration needs an ACTIVATION CODE issued by an administrator (codes.php). The code is bound to one card and one role,
   is single use and expires, so knowing a card number is not enough to create an account, and nobody can make themselves an admin.
   There is deliberately no public list of cards any more. */
if ($action === 'register') {
  $ip = client_ip();
  /* every attempt counts toward the per-address limit; a wrong code counts toward a stricter one */
  if (throttle_count($pdo, 'reg:ip:' . $ip, 900) >= 30 || throttle_count($pdo, 'regfail:ip:' . $ip, 900) >= 8)
    out(false, 'Too many attempts. Please wait a few minutes and try again.', [], 429);
  throttle_hit($pdo, 'reg:ip:' . $ip);

  $name = trim((string)($d['name'] ?? ''));
  $email = strtolower(trim((string)($d['email'] ?? '')));
  $pw = (string)($d['password'] ?? '');
  $code = normalize_code($d['code'] ?? '');

  if (strlen($name) < 2 || strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190 || strlen($pw) < 8 || strlen($pw) > 200)
    out(false, 'Please check your details and try again. The password needs at least 8 characters.');
  $badCode = 'That activation code is not valid, has expired, or was already used. Ask your administrator for a new one.';
  if (strlen($code) !== 12) { throttle_hit($pdo, 'regfail:ip:' . $ip); out(false, $badCode); }

  /* One transaction: lock the code and the card, create the account, mark the code used. Two requests with the same code (or
     two codes for the same card) cannot both succeed: the second waits on the lock, then finds the code used / the card taken,
     and the UNIQUE keys on users.rfid and users.email are the last line of defence. */
  $pdo->beginTransaction();
  try {
    $c = rows($pdo, 'SELECT *, (expires_at > NOW()) AS live FROM activation_codes WHERE code_hash = ? FOR UPDATE', [hash_code($code)])[0] ?? null;
    $card = $c ? (rows($pdo, 'SELECT * FROM cards WHERE rfid = ? FOR UPDATE', [$c['card_uid']])[0] ?? null) : null;
    $okCode = $c && $card && $c['used_at'] === null && $c['revoked_at'] === null
      && (int)$c['live'] === 1   /* compared inside the database, so PHP and DB time zones cannot disagree */
      && $card['status'] === 'active' && $card['role'] === $c['role']
      && !($card['is_simulated'] && !dev_mode());
    if (!$okCode) { $pdo->rollBack(); throttle_hit($pdo, 'regfail:ip:' . $ip); out(false, $badCode); }

    if (rows($pdo, 'SELECT 1 FROM users WHERE rfid = ? OR email = ?', [$card['rfid'], $email])) {
      $pdo->rollBack();
      out(false, 'That email is already registered, or this card already has an account.');
    }
    $pdo->prepare('INSERT INTO users (full_name, rfid, email, password_hash, role, is_simulated) VALUES (?,?,?,?,?,?)')
        ->execute([$name, $card['rfid'], $email, password_hash($pw, PASSWORD_DEFAULT), $card['role'], (int)$card['is_simulated']]);
    $uid = (int)$pdo->lastInsertId();
    $use = $pdo->prepare('UPDATE activation_codes SET used_at = NOW(), used_by = ? WHERE id = ? AND used_at IS NULL AND revoked_at IS NULL');
    $use->execute([$uid, $c['id']]);
    if ($use->rowCount() !== 1) { $pdo->rollBack(); out(false, $badCode); }
    $pdo->commit();
  } catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($e->getCode() === '23000') out(false, 'That email is already registered, or this card already has an account.');
    error_log('segbin: register failed: ' . $e->getCode());
    out(false, 'Registration failed. Please try again.', [], 500);
  }
  audit('account_registered', 'user', $uid, ['role' => $card['role']], $uid, 'registration');
  out(true, 'Account created as ' . $card['role'] . '. You can now log in with your email and password.');
}

if ($action === 'login') {
  $raw = strtolower(trim((string)($d['id'] ?? ''))); $pw = (string)($d['password'] ?? '');
  $ip = client_ip();
  $idBucket = 'login:id:' . sha1($raw);
  if (throttle_count($pdo, $idBucket, 900) >= 5 || throttle_count($pdo, 'login:ip:' . $ip, 900) >= 40)
    out(false, 'Too many failed attempts. Please wait a few minutes and try again.', [], 429);

  $q = $pdo->prepare('SELECT * FROM users WHERE rfid = ? OR email = ?');
  $q->execute([normalize_uid($raw) ?? '', $raw]);
  $u = $q->fetch();

  /* always run a password check, so the response time does not reveal whether the account exists */
  $hash = $u['password_hash'] ?? '$2y$10$usesomesillystringforsaltuQ8w1x2y3z4A5B6C7D8E9F0G1H2I3J4';
  $pwOk = password_verify($pw, $hash);
  if (!$u || !$pwOk) { throttle_hit($pdo, $idBucket); throttle_hit($pdo, 'login:ip:' . $ip); out(false, 'Wrong RFID/email or password.'); }
  if ($u['status'] !== 'active') out(false, 'This account is disabled. Please contact your administrator.');
  /* simulated (test) accounts are kept for development, but can never log in to a production system */
  if ((int)$u['is_simulated'] && !dev_mode()) out(false, 'This is a simulated test account. It can only be used in development mode.');

  throttle_clear($pdo, $idBucket);
  $t = time();
  session_reset_login(['uid' => $u['id'], 'role' => $u['role'], 'name' => $u['full_name'], 'born' => $t, 'seen' => $t, 'rotated' => $t]);

  if ($u['role'] === 'admin') out(true, 'Logged in. Opening the admin dashboard...', ['redirect' => 'admin.php']);
  out(true, 'Logged in. You have ' . $u['points'] . ' EcoPoints.', ['redirect' => 'user.php']);
}

out(false, 'Unknown request.');
