<?php
session_start();
date_default_timezone_set('Asia/Manila');

$pdo = new PDO('mysql:host=' . (getenv('DB_HOST') ?: 'localhost') . ';dbname=' . (getenv('DB_NAME') ?: 'segbin_db') . ';charset=utf8mb4', getenv('DB_USER') ?: 'root', getenv('DB_PASS') ?: '', [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

/* Shared secret between the bin (ESP32 or the simulator) and bin_api.php. Change it, and use the same value in the ESP32 code. */
define('BIN_KEY', getenv('BIN_KEY') ?: 'segbin-2026');   /* override with BIN_KEY in .env / docker-compose for the real bin */

/* ---------- development RFID simulator (no hardware yet) ----------
   Simulated cards live in a reserved UID range that real cards must not use. They are NOT real card UIDs.
   bin_api.php only accepts them from source "simulator" and rejects them from source "hardware", so simulated
   and hardware deposits never mix. A deposit is simulated when its user's rfid starts with DEV_RFID_PREFIX. */
const DEV_RFID_PREFIX = '90000000';
function dev_mode() { return (getenv('APP_ENV') ?: 'development') !== 'production'; }
function is_dev_rfid($rfid) { return strncmp((string)$rfid, DEV_RFID_PREFIX, strlen(DEV_RFID_PREFIX)) === 0; }
/* separate key for the browser simulator, so the real BIN_KEY (for the ESP32) is never sent to a web page */
function sim_key() { return substr(hash_hmac('sha256', 'simulator', BIN_KEY), 0, 32); }

/* Bin categories. led = colour the bin LED shows when the deposit is correct. */
const CATS = [
  'bio' => ['name' => 'Biodegradable',     'points' => 5,  'led' => 'Green', 'color' => '#6fd04a', 'css' => 'var(--bio)'],
  'non' => ['name' => 'Non-biodegradable', 'points' => 3,  'led' => 'Grey',  'color' => '#c3cbd0', 'css' => 'var(--non)'],
  'rec' => ['name' => 'Recyclable',        'points' => 10, 'led' => 'Blue',   'color' => '#3d9bff', 'css' => 'var(--rec)'],
];

const REWARDS = [
  'kit'     => ['name' => 'School supplies kit',       'cost' => 100, 'desc' => 'Notebooks, pens, and folders from the school booth.'],
  'tumbler' => ['name' => 'Reusable tumbler',          'cost' => 250, 'desc' => 'An insulated bottle to cut down on single-use plastic.'],
  'voucher' => ['name' => 'Canteen or co-op voucher',  'cost' => 500, 'desc' => 'Good for a meal or groceries.'],
];

/* Items for the bin simulator: [name, category, why] */
/* Generic items + the camera's brand list (items.php, 150 items). */
define('ITEMS', array_merge([
  ['Banana peel',         'bio', 'Food scraps break down naturally.'],
  ['Plastic bottle',      'rec', 'Clean plastic can be processed into new products.'],
  ['Snack wrapper',       'non', 'Mixed-material wrappers cannot be recycled or composted.'],
  ['Cardboard box',       'rec', 'Paper and cardboard are recyclable.'],
  ['Apple core',          'bio', 'Fruit waste is biodegradable.'],
  ['Aluminum can',        'rec', 'Metal cans are recyclable.'],
  ['Used tissue',         'non', 'Used tissue is residual waste.'],
  ['Vegetable trimmings', 'bio', 'Plant scraps are biodegradable.'],
  ['Styrofoam cup',       'non', 'Styrofoam is residual waste.'],
  ['Dry leaves',          'bio', 'Dry leaves decompose naturally.'],
  ['Old newspaper',       'rec', 'Paper is recyclable.'],
], require __DIR__ . '/items.php'));

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function csrf() {
  if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
  return $_SESSION['csrf'];
}
function check_csrf() {
  if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(403); exit('Invalid request.'); }
}
function require_admin() {
  if (($_SESSION['role'] ?? '') !== 'admin') { header('Location: login.html'); exit; }
}
function require_student() {
  if (($_SESSION['role'] ?? '') !== 'student') { header('Location: login.html'); exit; }
}

/* ---------- small helpers used by the new pages ---------- */
function rows($pdo, $sql, $params = []) { $s = $pdo->prepare($sql); $s->execute($params); return $s->fetchAll(); }

/* redirect back to a page with a message (ok) or an error */
function go($page, $msg, $ok = true) { header('Location: ' . $page . '?' . ($ok ? 'msg=' : 'err=') . urlencode($msg)); exit; }

/* a bin counts as full while it has an open alert */
function bin_full($pdo, $bin) {
  $s = $pdo->prepare("SELECT 1 FROM alerts WHERE bin = ? AND status = 'open' LIMIT 1");
  $s->execute([$bin]);
  return (bool)$s->fetch();
}

function fmt_time($ts) { return $ts ? date('M j, g:i A', strtotime($ts)) : ''; }

function pill($text, $kind = '') { return '<span class="pill ' . h($kind) . '">' . h($text) . '</span>'; }
function dep_pill($s) {
  $m = ['accepted' => ['Accepted', 'ok'], 'wrong' => ['Wrong bin', 'bad'], 'blocked' => ['Bin full', 'warn']];
  return pill(...($m[$s] ?? [$s, '']));
}
function red_pill($s) {
  $m = ['pending' => ['Pending', 'warn'], 'approved' => ['Approved', 'ok'], 'declined' => ['Declined', 'bad']];
  return pill(...($m[$s] ?? [$s, '']));
}
function alert_pill($s) { return $s === 'open' ? pill('Open: bin full', 'bad') : pill('Emptied', 'ok'); }

/* ---------- progress helpers (dashboards) ---------- */
function initials($name) {
  $out = '';
  foreach (array_slice(preg_split('/\s+/', trim($name)), 0, 2) as $w)
    $out .= function_exists('mb_substr') ? mb_strtoupper(mb_substr($w, 0, 1)) : strtoupper(substr($w, 0, 1));
  return $out !== '' ? $out : '?';
}

/* the next reward a user is working toward: [name, cost, pct, need], or null when every reward is unlocked */
function next_reward($pts) {
  foreach (REWARDS as $r)
    if ($pts < $r['cost']) return ['name' => $r['name'], 'cost' => $r['cost'], 'pct' => (int)round($pts / $r['cost'] * 100), 'need' => $r['cost'] - $pts];
  return null;
}

/* stacked bar of accepted items per bin, with a legend. $c = ['bio' => n, 'non' => n, 'rec' => n] */
function catbar($c) {
  $bar = ''; $leg = '';
  foreach (CATS as $k => $cat) {
    $n = (int)($c[$k] ?? 0);
    if ($n) $bar .= '<span style="flex:' . $n . ';background:' . h($cat['css']) . '"></span>';
    $leg .= '<span><i style="background:' . h($cat['css']) . '"></i>' . h($cat['name']) . ' <b>' . $n . '</b></span>';
  }
  return '<div class="catbar">' . $bar . '</div><div class="catleg">' . $leg . '</div>';
}

/* a one-button POST form with CSRF. $fields = hidden inputs. $confirm = optional "Are you sure?" text. */
function post_btn($action, $fields, $label, $cls = 'btn sm', $confirm = '', $disabled = false) {
  $f = '<input type="hidden" name="csrf" value="' . h(csrf()) . '">';
  foreach ($fields as $k => $v) $f .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
  $c = $confirm ? ' onsubmit="return confirm(\'' . h(addslashes($confirm)) . '\')"' : '';
  return '<form method="post" action="' . h($action) . '" class="inline"' . $c . '>' . $f
    . '<button class="' . h($cls) . '"' . ($disabled ? ' disabled' : '') . '>' . h($label) . '</button></form>';
}

/* the three bin tiles (green / grey / blue) used on both dashboards */
function bin_tiles($pdo, $admin = false) {
  $open = [];
  foreach (rows($pdo, "SELECT * FROM alerts WHERE status = 'open'") as $a) $open[$a['bin']] = $a;
  $out = '';
  foreach (CATS as $k => $c) {
    $a = $open[$k] ?? null;
    $out .= '<div class="card bin-tile" style="--c:' . h($c['css']) . '"><h3>' . h($c['name']) . '</h3>'
      . ($a ? pill('Full', 'bad') : pill('Not full', 'ok'))
      . '<p>' . ($a ? 'Reported by ' . h($a['user_name']) . ' on ' . h(fmt_time($a['created_at'])) : 'Accepting deposits.') . '</p>'
      . ($admin ? post_btn('admin_action.php', ['act' => 'empty', 'bin' => $k], 'Done emptying', 'btn sm', '', !$a) : '')
      . '</div>';
  }
  return $out;
}
