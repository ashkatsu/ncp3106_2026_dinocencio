<?php
/* Bin API. PHASE 1 STATE:

   * HARDWARE (ESP32): DISABLED. The old shared-key "tap"/"deposit" calls let anyone who knew the key award points to any account,
     so they were removed. Hardware requests fail closed (HTTP 503) until the authenticated disposal-session backend (Phase 3)
     exists. Nothing here accepts a key, and no hardware secret is stored in this file or sent to a browser.
   * SIMULATOR (bin.php): kept for development. It works ONLY for a logged-in administrator, only when APP_ENV=development, with
     a CSRF token, and only for SIMULATED accounts (users.is_simulated = 1). It can never touch a real student's points.

   GET  bin_api.php?status=1   -> {"ok":true,"full":{"bio":false,...}}   (administrators in development mode also get "recent")
   POST bin_api.php  {"action":"tap","rfid":"..."} | {"action":"deposit","rfid":"...","chosen":"rec","item":"Plastic bottle"}
        header X-CSRF-Token: the page's token */
require __DIR__ . '/config.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

function out($arr) { echo json_encode($arr); exit; }
function fail($status, $message, $buzzer = false) { out(['ok' => false, 'status' => $status, 'led' => null, 'buzzer' => $buzzer, 'message' => $message]); }

$admin = current_user();
$admin = ($admin && $admin['role'] === 'admin') ? $admin : null;

/* READ: which bins are reported full. No names or other personal data. */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  if (!isset($_GET['status'])) { http_response_code(400); fail('unknown', 'Unknown request.'); }
  $full = [];
  foreach (CATS as $k => $c) $full[$k] = bin_full($pdo, $k);
  $res = ['ok' => true, 'full' => $full];
  if ($admin && dev_mode())
    $res['recent'] = rows($pdo, 'SELECT d.item, d.status, d.points, u.full_name FROM deposits d JOIN users u ON u.id = d.user_id WHERE u.is_simulated = 1 ORDER BY d.id DESC LIMIT 6');
  out($res);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); fail('unknown', 'Method not allowed.'); }

/* Everything that changes data: simulator only (administrator + development mode). Anything else is a hardware request and is refused. */
if (!$admin || !dev_mode()) {
  http_response_code(503);
  fail('disabled', 'Hardware endpoints are disabled until the authenticated disposal-session backend is installed. The simulator is for administrators in development mode only.');
}
if (!hash_equals(csrf(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) { http_response_code(403); fail('denied', 'Invalid request.'); }
session_write_close();

$d = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $d['action'] ?? '';
$rfid = normalize_uid($d['rfid'] ?? '') ?? '';
$user = rows($pdo, 'SELECT * FROM users WHERE rfid = ?', [$rfid])[0] ?? null;
/* simulated accounts only: real balances are never reachable from here */
if ($user && !(int)$user['is_simulated']) fail('unknown', 'The simulator only accepts simulated cards.');

function check_user($user) {
  if (!$user) fail('unknown', 'Card not registered. Create the account with an activation code first.');
  if ($user['status'] !== 'active') fail('unknown', 'This account is disabled.');
  if ($user['role'] !== 'student') fail('unknown', 'Admin cards cannot make deposits. Use a student card.');
}

if ($action === 'tap') {
  check_user($user);
  out(['ok' => true, 'name' => $user['full_name'], 'points' => (int)$user['points'], 'message' => 'Hello, ' . $user['full_name'] . '.']);
}

if ($action === 'deposit') {
  check_user($user);
  $chosen = $d['chosen'] ?? '';

  /* the simulator sends an item name; the category comes from the server's own list, never from the browser */
  $item = null; $actual = null;
  if (!empty($d['item'])) {
    foreach (ITEMS as $i) if ($i[0] === $d['item']) { $item = $i[0]; $actual = $i[1]; $why = $i[2]; }
  }
  if (!$actual || !isset(CATS[$chosen])) fail('unknown', 'Item or compartment not recognised.');

  $uid = (int)$user['id'];
  $status = bin_full($pdo, $actual) ? 'blocked' : ($chosen !== $actual ? 'wrong' : 'accepted');

  /* The deposit row and its earning are one transaction. Points come from the settings table (server side) and are booked in the
     points ledger by ledger_earn(), which accepts SIMULATED accounts only until Phase 3 (verified disposals). */
  try {
    [$pts, $balance] = tx(function ($pdo) use ($uid, $item, $chosen, $actual, $status) {
      $u = lock_user($pdo, $uid);
      $pdo->prepare('INSERT INTO deposits (user_id, item, chosen, actual, status, points) VALUES (?,?,?,?,?,0)')->execute([$uid, $item, $chosen, $actual, $status]);
      $dep = (int)$pdo->lastInsertId();
      $pts = 0;
      if ($status === 'accepted') {
        [$lid, $pts] = ledger_earn($pdo, $u, $actual, $dep);
        if ($lid) $pdo->prepare('UPDATE deposits SET points = ?, ledger_id = ? WHERE id = ?')->execute([$pts, $lid, $dep]);
      }
      return [$pts, (int)$u['points']];
    });
  } catch (LedgerError $e) { fail('unknown', $e->getMessage()); }

  if ($status === 'blocked') out(['ok' => false, 'status' => 'blocked', 'led' => null, 'buzzer' => true, 'balance' => $balance,
    'message' => CATS[$actual]['name'] . ' bin is full. Do not deposit. Please wait for the admin to empty it.']);
  if ($status === 'wrong') out(['ok' => false, 'status' => 'wrong', 'led' => null, 'buzzer' => false, 'balance' => $balance,
    'message' => 'Not quite. ' . $item . ' goes in ' . CATS[$actual]['name'] . '. No points.']);
  out(['ok' => true, 'status' => 'accepted', 'led' => CATS[$actual]['color'], 'led_name' => CATS[$actual]['led'], 'buzzer' => false,
    'points' => $pts, 'balance' => $balance, 'message' => $why . ' +' . $pts . ' points.' . ($pts < cat_points($actual) ? ' (Daily earning limit reached.)' : '')]);
}

fail('unknown', 'Unknown request.');
