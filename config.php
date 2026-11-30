<?php
require_once __DIR__ . '/lib/env.php';

/* Never print PHP errors or stack traces to visitors (they can contain connection details). They go to the server log. */
ini_set('display_errors', '0');
ini_set('log_errors', '1');
date_default_timezone_set('Asia/Manila');

/* ---------- sessions ----------
   Safe cookie: HttpOnly, SameSite=Lax, Secure when served over HTTPS. Scripts without a login (CLI tools, device endpoints)
   define NO_SESSION first and never get a cookie.
   Idle expiry: SESSION_IDLE_MINUTES (default 30) without a request logs the user out; SESSION_MAX_HOURS (default 12) is the
   longest a login lasts at all. The session id is replaced at login and then rotated regularly (see session_rotate()). */
function session_idle_seconds() { return 60 * max(1, min(720, (int)env_val('SESSION_IDLE_MINUTES', '30'))); }
function session_max_seconds() { return 3600 * max(1, min(72, (int)env_val('SESSION_MAX_HOURS', '12'))); }
function session_rotate_seconds() { return min(900, intdiv(session_idle_seconds(), 2)); }
function session_cookie_opts() {
  return ['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'];
}
/* Move the logged-in session to a new id. The OLD id keeps no login data, only a pointer to the new id for 60 seconds, so a
   request that was already in flight with the old cookie still works; after that the old id is worthless. */
function session_rotate() {
  $data = $_SESSION;
  $new = session_create_id();
  $_SESSION = ['moved_to' => $new, 'moved_at' => time()];
  session_write_close();
  ini_set('session.use_strict_mode', '0'); session_id($new); session_start(); ini_set('session.use_strict_mode', '1');
  $_SESSION = $data;
  $_SESSION['rotated'] = time();
}
/* a fresh, empty session (login, logout, expiry): the old id is deleted */
function session_reset_login($keep = []) { $_SESSION = $keep; session_regenerate_id(true); }
function session_guard() {
  $now = time();
  if (isset($_SESSION['moved_to'])) {
    if ($now - (int)$_SESSION['moved_at'] > 60) { session_reset_login(); return; }   /* stale rotated id */
    $to = (string)$_SESSION['moved_to'];
    session_write_close();
    ini_set('session.use_strict_mode', '0'); session_id($to); session_start(); ini_set('session.use_strict_mode', '1');
  }
  if (empty($_SESSION['uid'])) return;
  $born = (int)($_SESSION['born'] ?? 0); $seen = (int)($_SESSION['seen'] ?? 0);
  if (!$born) { $born = $_SESSION['born'] = $now; }
  if (($seen && $now - $seen > session_idle_seconds()) || $now - $born > session_max_seconds()) { session_reset_login(['expired' => 1]); return; }
  $_SESSION['seen'] = $now;
  if ($now - (int)($_SESSION['rotated'] ?? $born) >= session_rotate_seconds()) session_rotate();
}
if (PHP_SAPI !== 'cli' && !defined('NO_SESSION') && session_status() === PHP_SESSION_NONE) {
  ini_set('session.use_strict_mode', '1');
  ini_set('session.use_only_cookies', '1');
  ini_set('session.gc_maxlifetime', (string)max(1440, session_idle_seconds() + 120));
  session_set_cookie_params(session_cookie_opts());
  session_start();
  session_guard();
}

/* Database. The password is never put in an error message. */
try {
  $pdo = new PDO('mysql:host=' . env_val('DB_HOST', 'localhost') . ';dbname=' . env_val('DB_NAME', 'segbin_db') . ';charset=utf8mb4', env_val('DB_USER', 'root'), env_val('DB_PASS', ''), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
} catch (PDOException $e) {
  error_log('segbin: database connection failed (code ' . $e->getCode() . ')');
  if (PHP_SAPI === 'cli') { fwrite(STDERR, "Database connection failed (code " . $e->getCode() . "). Check DB_HOST / DB_NAME / DB_USER / DB_PASS and that the database exists.\n"); exit(1); }
  http_response_code(503);
  header('Content-Type: text/plain; charset=utf-8');
  exit('Service temporarily unavailable.');
}

/* ---------- schema version ----------
   The code below needs the database at SCHEMA_VERSION. If a migration is missing, or one is running / was interrupted
   (status 'started'), web requests get a maintenance page (HTTP 503) instead of failing half-way, and CLI tools stop.
   tools/migrate.php defines SKIP_SCHEMA_CHECK. A database NEWER than the code is accepted (migrations are additive). */
const SCHEMA_VERSION = '003';
function schema_state($pdo) {
  try { $r = $pdo->query("SELECT COALESCE(SUM(version = '" . SCHEMA_VERSION . "' AND status = 'applied'), 0) ok, COALESCE(SUM(status <> 'applied'), 0) busy FROM schema_migrations")->fetch(); }
  catch (PDOException $e) { return 'missing'; }
  return (int)$r['busy'] ? 'migrating' : ((int)$r['ok'] ? 'ok' : 'pending');
}
if (!defined('SKIP_SCHEMA_CHECK') && ($schemaState = schema_state($pdo)) !== 'ok') {
  error_log('segbin: database schema not ready (' . $schemaState . ', code needs ' . SCHEMA_VERSION . '). Run tools/migrate.php');
  if (PHP_SAPI === 'cli') { fwrite(STDERR, "The database is not up to date ($schemaState; this code needs migration " . SCHEMA_VERSION . "). Back up, then run: php tools/migrate.php\n"); exit(2); }
  http_response_code(503);
  header('Retry-After: 120');
  header('Cache-Control: no-store');
  header('Content-Type: text/plain; charset=utf-8');
  exit('SegBin is being updated (maintenance). Please try again in a few minutes.');
}

/* ---------- mode ----------
   PRODUCTION is the default. Development features (the bin simulator, simulated cards) exist only when APP_ENV=development
   is set on purpose. Hardware uses device_api.php (lib/devices.php): physical devices work in both modes, SIMULATED devices and
   stations only in development. */
function dev_mode() { return strtolower((string)env_val('APP_ENV', 'production')) === 'development'; }

/* Simulated cards live in a reserved UID range that real cards must not use. The authoritative marker is users.is_simulated /
   cards.is_simulated (set when the card is created); the prefix is only the rule that keeps real cards out of the range. */
const DEV_RFID_PREFIX = '90000000';
function is_dev_rfid($rfid) { return strncmp((string)$rfid, DEV_RFID_PREFIX, strlen(DEV_RFID_PREFIX)) === 0; }
/* SQL fragment: leave simulated accounts out of statistics (production). In development they are included and a banner says so.
   $col = the column holding a users.id, for example "d.user_id". */
function sim_filter($col) { return dev_mode() ? '' : " AND $col IN (SELECT id FROM users WHERE is_simulated = 0)"; }

/* Bin categories. led = colour the bin LED shows when the deposit is correct.
   Points per category are NOT here any more: they live in the settings table (administrator-editable, cat_points()).
   Rewards live in the rewards table (catalogue + inventory), see lib/rewards.php. */
const CATS = [
  'bio' => ['name' => 'Biodegradable',     'led' => 'Green', 'color' => '#6fd04a', 'css' => 'var(--bio)'],
  'non' => ['name' => 'Non-biodegradable', 'led' => 'Grey',  'color' => '#c3cbd0', 'css' => 'var(--non)'],
  'rec' => ['name' => 'Recyclable',        'led' => 'Blue',   'color' => '#3d9bff', 'css' => 'var(--rec)'],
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

/* ---------- who is logged in ----------
   The role and status are read from the database on every request, so disabling or demoting an account takes effect
   immediately (a stale session cookie cannot keep admin rights). Returns null when nobody valid is logged in. */
function current_user() {
  global $pdo; static $u = false;
  if ($u !== false) return $u;
  $u = null;
  if (!empty($_SESSION['uid'])) {
    $s = $pdo->prepare('SELECT id, full_name, role, status, is_simulated FROM users WHERE id = ?');
    $s->execute([(int)$_SESSION['uid']]);
    $row = $s->fetch();
    /* simulated (test) accounts exist only in development mode: an existing session of one is ended in production */
    if ($row && $row['status'] === 'active' && (!(int)$row['is_simulated'] || dev_mode())) { $u = $row; $_SESSION['role'] = $row['role']; $_SESSION['name'] = $row['full_name']; }
    else { $_SESSION = []; }
  }
  return $u;
}
/* who is acting, for the lifecycle functions */
function actor() { $u = current_user(); return $u ? ['id' => (int)$u['id'], 'role' => $u['role']] : null; }
function require_admin() {
  $u = current_user();
  if (!$u) { header('Location: login.html'); exit; }
  if ($u['role'] !== 'admin') { http_response_code(403); exit('Administrators only.'); }
}
function require_student() {
  $u = current_user();
  if (!$u) { header('Location: login.html'); exit; }
  if ($u['role'] !== 'student') { header('Location: ' . ($u['role'] === 'admin' ? 'admin.php' : 'login.html')); exit; }
}
/* development-only pages (the simulator): not found in production */
function require_dev() { if (!dev_mode()) { http_response_code(404); exit('Not found.'); } }


/* ---------- small helpers used by the new pages ---------- */
function rows($pdo, $sql, $params = []) { $s = $pdo->prepare($sql); $s->execute($params); return $s->fetchAll(); }

/* redirect back to a page with a message (ok) or an error. $page may end with #view */
function go($page, $msg, $ok = true) {
  [$p, $hash] = array_pad(explode('#', $page, 2), 2, '');
  header('Location: ' . $p . (strpos($p, '?') === false ? '?' : '&') . ($ok ? 'msg=' : 'err=') . urlencode($msg) . ($hash !== '' ? '#' . $hash : ''));
  exit;
}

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
function red_pill($s) { return pill(...(REDEEM_STATES[$s] ?? [$s, ''])); }
function alert_pill($s) { return $s === 'open' ? pill('Open: bin full', 'bad') : ($s === 'cancelled' ? pill('Cancelled') : pill('Emptied', 'ok')); }

/* ---------- progress helpers (dashboards) ---------- */
function initials($name) {
  $out = '';
  foreach (array_slice(preg_split('/\s+/', trim($name)), 0, 2) as $w)
    $out .= function_exists('mb_substr') ? mb_strtoupper(mb_substr($w, 0, 1)) : strtoupper(substr($w, 0, 1));
  return $out !== '' ? $out : '?';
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

require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/ledger.php';
require_once __DIR__ . '/lib/rewards.php';
require_once __DIR__ . '/lib/devices.php';    /* Phase 3: device registry + request authentication */
require_once __DIR__ . '/lib/disposal.php';   /* Phase 3: disposal sessions, command queue, verification, earning */
