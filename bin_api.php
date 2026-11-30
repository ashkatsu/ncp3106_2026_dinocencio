<?php
/* Bin API (website side). PHASE 3 STATE:

   * HARDWARE does NOT use this file. ESP32 bin controllers and camera kiosks use device_api.php (per-device signed requests,
     lib/devices.php). The old shared-key / unauthenticated "tap" and "deposit" calls are gone and answer HTTP 410.
   * SIMULATOR (bin.php): development mode + logged-in administrator + CSRF token only. It drives the SAME server-side state
     machine as the hardware (device_dispatch() in lib/disposal.php), acting as the SIMULATED devices of a SIMULATED station
     (tools/device.php seed-sim). It cannot skip a state, cannot use a physical station or device, cannot touch real cards or
     accounts, and never holds a device credential (nothing secret is sent to the browser).

   GET  bin_api.php?status=1              -> {"ok":true,"full":{"bio":false,...},"compartments":[...]}   sensor status (Phase 4), no personal data
   GET  bin_api.php?sim_state=SIM-01      -> simulator view of a simulated station (administrator, development)
   POST bin_api.php {"action":"sim","station":"SIM-01","op":"tap|classify|reading|availability|poll|ack|verify|cancel|heartbeat", ...}
        {"action":"sim_timeout","station":"SIM-01"}   development only: make the running simulated session's deadline due now
        {"action":"sim_offline","station":"SIM-01"}   development only: age the simulated readings past their validity (sensor offline)
        header X-CSRF-Token: the page's token */
require __DIR__ . '/config.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

function out($arr, $http = 200) { http_response_code($http); echo json_encode($arr); exit; }

$admin = current_user();
$admin = ($admin && $admin['role'] === 'admin') ? $admin : null;
$simOk = $admin && dev_mode();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  if (isset($_GET['status'])) {
    /* production: physical stations only. A compartment counts as full only when its SENSOR says Full (not because of a report) */
    $full = array_fill_keys(array_keys(CATS), false); $list = [];
    foreach (bin_overview($pdo, dev_mode() ? null : 0) as $s) foreach ($s['comps'] as $k => $m) {
      if ($m['state'] === 'full') $full[$k] = true;
      $list[] = ['station' => $s['code'], 'category' => $k, 'status' => $m['state'], 'fill_pct' => $m['state'] === 'offline' ? null : ($m['fill_pct'] === null ? null : (int)$m['fill_pct'])];
    }
    out(['ok' => true, 'full' => $full, 'compartments' => $list]);
  }
  if (isset($_GET['sim_state'])) {
    if (!$simOk) out(['ok' => false, 'code' => 'denied', 'message' => 'Simulator: administrators in development mode only.'], 403);
    $st = station_by_code($pdo, (string)$_GET['sim_state']);
    if (!$st || !(int)$st['is_simulated']) out(['ok' => false, 'code' => 'no_sim_station', 'message' => 'No simulated station. Run: php tools/device.php seed-sim'], 404);
    $s = rows($pdo, 'SELECT reference, state, category, label, deposit_verified, flags, TIMESTAMPDIFF(SECOND, NOW(), deadline_at) secs_left, end_reason FROM disposal_sessions WHERE station_id = ? ORDER BY id DESC LIMIT 1', [$st['id']])[0] ?? null;
    out(['ok' => true,
      'station' => ['code' => $st['code'], 'bypass' => (int)$st['dev_availability_bypass'], 'fault' => $st['fault']],
      'session' => $s,
      'compartments' => array_map(fn($c) => ['state' => comp_status($c)] + array_diff_key($c, ['fresh' => 1, 'availability_at' => 1, 'status' => 1]), rows($pdo, 'SELECT m.category, m.availability, m.availability_source, m.availability_at, m.status, m.position, m.fill_pct, m.distance_cm, m.sensor_error, m.empty_distance_cm, m.full_distance_cm, ' . fresh_sql() . ' fresh, TIMESTAMPDIFF(SECOND, m.availability_at, NOW()) age FROM compartments m WHERE m.station_id = ? ORDER BY m.id', [$st['id']])),
      'commands' => rows($pdo, 'SELECT command_id, action, status, ack_result, ack_position, delivery_count FROM device_commands WHERE station_id = ? ORDER BY id DESC LIMIT 6', [$st['id']]),
      'events' => rows($pdo, 'SELECT e.kind, e.code, e.from_state, e.to_state, e.created_at FROM disposal_events e WHERE e.station_id = ? ORDER BY e.id DESC LIMIT 14', [$st['id']]),
      'recent' => rows($pdo, 'SELECT ds.reference, ds.state, ds.points_awarded, ds.end_reason, u.full_name FROM disposal_sessions ds JOIN users u ON u.id = ds.user_id WHERE ds.station_id = ? ORDER BY ds.id DESC LIMIT 6', [$st['id']]),
    ]);
  }
  out(['ok' => false, 'code' => 'unknown', 'message' => 'Unknown request.'], 400);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'code' => 'method', 'message' => 'Method not allowed.'], 405);
$d = json_decode(file_get_contents('php://input'), true) ?: [];

/* the pre-Phase-3 calls: replaced by device_api.php (hardware) and the session simulator below */
if (in_array($d['action'] ?? '', ['tap', 'deposit'], true) || isset($d['key']))
  out(['ok' => false, 'status' => 'disabled', 'code' => 'replaced', 'message' => 'This endpoint was replaced. Hardware uses the authenticated device_api.php; the simulator uses disposal sessions.'], 410);
if (!$simOk) out(['ok' => false, 'status' => 'disabled', 'code' => 'denied', 'message' => 'The simulator is for administrators in development mode only. Hardware uses device_api.php.'], 403);
if (!hash_equals(csrf(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) out(['ok' => false, 'code' => 'denied', 'message' => 'Invalid request.'], 403);
session_write_close();

$st = station_by_code($pdo, (string)($d['station'] ?? 'SIM-01'));
if (!$st || !(int)$st['is_simulated']) out(['ok' => false, 'code' => 'no_sim_station', 'message' => 'Simulated station not found. Run: php tools/device.php seed-sim'], 404);

if (($d['action'] ?? '') === 'sim_timeout') {   /* time travel for testing timeouts: simulated sessions only, logged */
  $n = tx(function ($pdo) use ($st, $admin) {
    ds_lock_station($pdo, $st['id']);
    $u = $pdo->prepare('UPDATE disposal_sessions SET deadline_at = NOW() WHERE active_station = ? AND is_simulated = 1 AND deadline_at IS NOT NULL');
    $u->execute([(int)$st['id']]);
    if ($u->rowCount()) ds_log($pdo, null, (int)$st['id'], null, 'simulator', 'deadline_forced', [], null, null, (int)$admin['id']);
    return $u->rowCount();
  });
  if (!$n) out(['ok' => false, 'code' => 'nothing_due', 'message' => 'No running session with a deadline.'], 409);
  disposal_housekeeping();
  out(['ok' => true, 'code' => 'timeout_applied', 'message' => 'Deadline reached; timeouts applied.']);
}
if (($d['action'] ?? '') === 'sim_offline') {   /* simulated sensor stops reporting: its readings become older than the validity window */
  tx(function ($pdo) use ($st, $admin) {
    ds_lock_station($pdo, $st['id']);
    $pdo->prepare('UPDATE compartments SET availability_at = DATE_SUB(availability_at, INTERVAL ? SECOND) WHERE station_id = ? AND availability_at IS NOT NULL')->execute([(int)(setting_int('availability_max_age_seconds') ?? 300) + 1, (int)$st['id']]);
    ds_log($pdo, null, (int)$st['id'], null, 'simulator', 'readings_aged', [], null, null, (int)$admin['id']);
  });
  out(['ok' => true, 'code' => 'offline_applied', 'message' => 'The simulated readings are now older than the validity window: compartments are Offline until the next reading.']);
}
if (($d['action'] ?? '') !== 'sim') out(['ok' => false, 'code' => 'unknown', 'message' => 'Unknown request.'], 400);

/* act as the simulated device of this station that performs the operation (verified simulated + active) */
$op = (string)($d['op'] ?? '');
$type = ($op === 'classify') ? 'camera_kiosk' : 'bin_controller';
$dev = rows($pdo, "SELECT d.*, s.code station_code, s.status station_status, s.is_simulated station_simulated FROM devices d JOIN stations s ON s.id = d.station_id
                   WHERE d.station_id = ? AND d.device_type = ? AND d.is_simulated = 1 AND d.status = 'active' ORDER BY d.id LIMIT 1", [(int)$st['id'], $type])[0] ?? null;
if (!$dev) out(['ok' => false, 'code' => 'no_sim_device', 'message' => 'No active simulated ' . $type . ' at ' . $st['code'] . '. Run: php tools/device.php seed-sim'], 409);

$in = ['op' => $op] + array_intersect_key($d, array_flip(['uid', 'event_id', 'label', 'confidence', 'candidates', 'source', 'session_ref', 'compartment', 'compartments', 'command_id', 'result', 'position', 'position_source', 'detail', 'firmware', 'boot_id', 'faults']));
foreach (['classify', 'verify', 'availability', 'reading'] as $o) if ($op === $o && !isset($in['source'])) $in['source'] = 'simulated';
try {
  $r = device_dispatch($dev, $in);
  out($r['body'] + ['http' => $r['http']], 200);
} catch (DeviceError $e) {
  out(['ok' => false, 'code' => $e->codeName, 'message' => $e->getMessage(), 'http' => $e->http] + $e->extra, 200);
}
