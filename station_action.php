<?php
/* Administrator actions for stations, devices and disposal sessions under review. POST + CSRF only; every change is made by
   lib/devices.php or lib/disposal.php in one transaction together with its audit row. No credential is ever displayed here. */
require __DIR__ . '/config.php';
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: stations.php'); exit; }
check_csrf();
$me = actor();
$act = $_POST['act'] ?? '';

try {
  switch ($act) {
    case 'review':
      $s = disposal_review($me['id'], $_POST['ref'] ?? '', $_POST['outcome'] ?? '', $_POST['note'] ?? '', ($_POST['closed'] ?? '') === '1');
      go('stations.php?session=' . urlencode($s['reference']) . '#session', 'Session ' . $s['reference'] . ' resolved: ' . $s['state'] . ($s['points_awarded'] ? ', ' . (int)$s['points_awarded'] . ' points awarded' : ', no points') . '. The station is free again.');
    case 'device':
      $to = $_POST['to'] ?? '';
      $ok = device_set_status($_POST['uid'] ?? '', $to, $_POST['reason'] ?? '');
      go('stations.php#devices', $ok ? 'Device ' . ($_POST['uid'] ?? '') . ' is now ' . $to . '.' : 'Nothing changed.');
    case 'device_add':
      $uid = device_create($_POST['station'] ?? '', $_POST['type'] ?? '', $_POST['name'] ?? '', trim((string)($_POST['uid'] ?? '')) ?: null);
      go('stations.php#devices', 'Device ' . $uid . ' registered (disabled). Issue its credential on the server: php tools/device.php issue ' . $uid);
    case 'station_add':
      station_create($_POST['code'] ?? '', $_POST['name'] ?? '', $_POST['location'] ?? '', false);
      go('stations.php#stations', 'Station created.');
    case 'calibrate':   /* Phase 4: ultrasonic calibration measured on the real bin (audited) */
      bin_calibrate($_POST['code'] ?? '', (string)($_POST['cat'] ?? ''), $_POST['empty'] ?? '', $_POST['full'] ?? '');
      go('stations.php#stations', 'Calibration saved. The compartment stays closed until the next valid reading.');
    case 'clear_fault':
      $ok = station_clear_fault($_POST['code'] ?? '', $_POST['note'] ?? '');
      go('stations.php#stations', $ok ? 'Fault cleared.' : 'That station has no fault.');
    case 'recover':
      $id = station_recover($_POST['code'] ?? '');
      go('stations.php#stations', 'Safe-close request ' . $id . ' queued (expires in 60 s). The bin reports the result.');
    case 'bypass':   /* development only, simulated stations only, visible and audited */
      if (!dev_mode()) go('stations.php#stations', 'The availability bypass exists only in development mode.', false);
      $code = (string)($_POST['code'] ?? ''); $on = ($_POST['on'] ?? '') === '1' ? 1 : 0;
      tx(function ($pdo) use ($code, $on) {
        $st = rows($pdo, 'SELECT * FROM stations WHERE code = ? FOR UPDATE', [$code])[0] ?? null;
        if (!$st || !(int)$st['is_simulated']) throw new LedgerError('The bypass is only possible for simulated stations.');
        $pdo->prepare('UPDATE stations SET dev_availability_bypass = ? WHERE id = ?')->execute([$on, (int)$st['id']]);
        ds_log($pdo, null, (int)$st['id'], null, 'availability', $on ? 'dev_bypass_on' : 'dev_bypass_off', [], null, null, (int)$_SESSION['uid']);
        audit_tx($on ? 'dev_availability_bypass_on' : 'dev_availability_bypass_off', 'station', $code);
      });
      go('stations.php#stations', 'Development availability bypass ' . ($on ? 'ON (availability is NOT checked for this simulated station)' : 'off') . '.');
  }
} catch (LedgerError $e) {
  go('stations.php#' . (in_array($act, ['device', 'device_add'], true) ? 'devices' : ($act === 'review' ? 'review' : 'stations')), $e->getMessage(), false);
}
go('stations.php', 'Unknown action.', false);
