<?php
/* The bin talks to this file: the ESP32 in the real build, bin.php (simulator) for now.

   GET  bin_api.php?status=1
        -> {"ok":true,"full":{"bio":false,"non":true,"rec":false},"recent":[...]}
        The ESP32 can poll this to know which bins are full.

   POST bin_api.php  (JSON body, always include "key": BIN_KEY from config.php)
        The ESP32 sends BIN_KEY and no "source" (or "source":"hardware"). The browser simulator (bin.php) sends
        "source":"simulator" with sim_key(), and may only use simulated cards. See docs/HARDWARE_INTEGRATION.md.
        {"action":"tap",     "rfid":"2000000001"}
        {"action":"deposit", "rfid":"2000000001", "chosen":"rec", "actual":"rec"}   <- "actual" = category the camera detected
        {"action":"deposit", "rfid":"2000000001", "chosen":"rec", "item":"Plastic bottle"}   <- simulator sends the item name instead

   The deposit reply tells the bin what to do:
        "led":    colour for the LED (hex) when the deposit is correct, otherwise null
        "buzzer": true when the camera sees an item whose bin is reported full (do not deposit)
*/
require __DIR__ . '/config.php';
header('Content-Type: application/json');

function out($arr) { echo json_encode($arr); exit; }
function fail($status, $message, $buzzer = false) { out(['ok' => false, 'status' => $status, 'led' => null, 'buzzer' => $buzzer, 'message' => $message]); }

/* READ: bin status for the ESP32 and the simulator */
if (isset($_GET['status'])) {
  $full = [];
  foreach (CATS as $k => $c) $full[$k] = bin_full($pdo, $k);
  $recent = rows($pdo, 'SELECT d.item, d.status, d.points, u.full_name FROM deposits d JOIN users u ON u.id = d.user_id ORDER BY d.id DESC LIMIT 6');
  out(['ok' => true, 'full' => $full, 'recent' => $recent]);
}

$d = json_decode(file_get_contents('php://input'), true) ?: [];
/* "source" tells simulated traffic (bin.php) apart from the real ESP32. The ESP32 may omit it. */
$source = ($d['source'] ?? 'hardware') === 'simulator' ? 'simulator' : 'hardware';
if ($source === 'simulator' && !dev_mode()) { http_response_code(403); fail('denied', 'The simulator is disabled in production.'); }
if (!hash_equals($source === 'simulator' ? sim_key() : BIN_KEY, (string)($d['key'] ?? ''))) { http_response_code(403); fail('denied', 'Bad bin key.'); }

$action = $d['action'] ?? '';
$rfid = trim($d['rfid'] ?? '');
$user = rows($pdo, 'SELECT * FROM users WHERE rfid = ?', [$rfid])[0] ?? null;
if ($source === 'hardware' && is_dev_rfid($rfid)) fail('unknown', 'Simulated cards cannot be used on the real bin.');
if ($source === 'simulator' && $user && !is_dev_rfid($rfid)) fail('unknown', 'The simulator only accepts simulated cards.');

/* the RFID reader read a card */
function check_user($user) {
  if (!$user) fail('unknown', 'Card not registered. Register it on the login page first.');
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

  /* what the camera saw: an item name (simulator) or a detected category (ESP32 + camera) */
  $item = null; $actual = null;
  if (!empty($d['item'])) {
    foreach (ITEMS as $i) if ($i[0] === $d['item']) { $item = $i[0]; $actual = $i[1]; $why = $i[2]; }
  } elseif (isset(CATS[$d['actual'] ?? ''])) {
    $actual = $d['actual']; $item = CATS[$actual]['name'] . ' item'; $why = 'Correct bin.';
  }
  if (!$actual || !isset(CATS[$chosen])) fail('unknown', 'Item or compartment not recognised.');

  $uid = (int)$user['id'];
  $status = ''; $pts = 0;
  if (bin_full($pdo, $actual)) $status = 'blocked';
  elseif ($chosen !== $actual) $status = 'wrong';
  else { $status = 'accepted'; $pts = CATS[$actual]['points']; }

  $pdo->beginTransaction();
  if ($pts) $pdo->prepare('UPDATE users SET points = points + ? WHERE id = ?')->execute([$pts, $uid]);
  $pdo->prepare('INSERT INTO deposits (user_id, item, chosen, actual, status, points) VALUES (?,?,?,?,?,?)')->execute([$uid, $item, $chosen, $actual, $status, $pts]);
  $balance = (int)$pdo->query('SELECT points FROM users WHERE id = ' . $uid)->fetchColumn();
  $pdo->commit();

  if ($status === 'blocked') out(['ok' => false, 'status' => 'blocked', 'led' => null, 'buzzer' => true, 'balance' => $balance,
    'message' => CATS[$actual]['name'] . ' bin is full. Do not deposit. Please wait for the admin to empty it.']);
  if ($status === 'wrong') out(['ok' => false, 'status' => 'wrong', 'led' => null, 'buzzer' => false, 'balance' => $balance,
    'message' => 'Not quite. ' . $item . ' goes in ' . CATS[$actual]['name'] . '. No points.']);
  out(['ok' => true, 'status' => 'accepted', 'led' => CATS[$actual]['color'], 'led_name' => CATS[$actual]['led'], 'buzzer' => false,
    'points' => $pts, 'balance' => $balance, 'message' => $why . ' +' . $pts . ' points.']);
}

fail('unknown', 'Unknown request.');
