<?php
/* Device provisioning (Phase 3). Command line only: device credentials are shown ONLY here, once, on the server console.
   They are never displayed in the website and never reach a browser.
     docker compose exec web php tools/device.php keygen                         print a new DEVICE_CRED_KEY for .env (once per installation)
     docker compose exec web php tools/device.php list
     docker compose exec web php tools/device.php station-add ST-01 "Main lobby bin" [--location="Ground floor"]
     docker compose exec web php tools/device.php add ST-01 bin_controller "Lobby ESP32" [--uid=esp32-lobby-01]
     docker compose exec web php tools/device.php add ST-01 camera_kiosk "Lobby kiosk"
     docker compose exec web php tools/device.php issue <device_uid>            first credential (prints it once)
     docker compose exec web php tools/device.php rotate <device_uid>           new credential; the old one stops working at once
     docker compose exec web php tools/device.php enable|disable|revoke <device_uid> [--reason="..."]
     docker compose exec web php tools/device.php seed-sim                      DEVELOPMENT ONLY: simulated station SIM-01 + 2 simulated devices
   New devices start DISABLED: issue the credential, install it in the firmware, then enable the device (here or in the
   admin page Stations and devices). Revoking is immediate; a revoked device needs "rotate" and "enable" to work again.
   Run with -T in scripts so nothing is echoed to a terminal log by accident; do not paste credentials in chat or commits. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require __DIR__ . '/../config.php';

function say($s = '') { echo $s . PHP_EOL; }
$args = array_values(array_filter(array_slice($argv, 1), fn($a) => strncmp($a, '--', 2) !== 0));
$opt = []; foreach (array_slice($argv, 1) as $a) if (preg_match('/^--([a-z]+)=(.*)$/s', $a, $m)) $opt[$m[1]] = $m[2];
$cmd = $args[0] ?? '';

try {
  switch ($cmd) {
    case 'keygen':
      say('DEVICE_CRED_KEY=' . bin2hex(random_bytes(32)));
      say('Put this line into .env (never into Git). Changing it later invalidates EVERY device credential (rotate them all).');
      break;

    case 'list':
      foreach (rows($pdo, 'SELECT * FROM stations ORDER BY is_simulated, code') as $s) {
        say(sprintf('%s  %-30s %s%s%s', $s['code'], $s['name'], $s['status'], $s['is_simulated'] ? ' [simulated]' : '', $s['fault'] !== '' ? ' FAULT: ' . $s['fault'] : ''));
        foreach (rows($pdo, 'SELECT * FROM devices WHERE station_id = ? ORDER BY device_type, device_uid', [$s['id']]) as $d)
          say(sprintf('    %-26s %-15s %-9s cred v%d %s  heartbeat %s  fw %s%s', $d['device_uid'], $d['device_type'], $d['status'], $d['cred_version'], $d['cred_fingerprint'] ?: '-', $d['last_heartbeat_at'] ?: 'never', $d['firmware_version'] ?: '-', $d['fault_status'] !== '' ? ' faults: ' . $d['fault_status'] : ''));
      }
      break;

    case 'station-add':
      station_create($args[1] ?? '', $args[2] ?? '', $opt['location'] ?? '', false, 'cli');
      say('Station ' . strtoupper($args[1]) . ' created with compartments bio / non / rec (servo mapping NOT set: confirm it with the hardware team).');
      break;

    case 'add':
      $uid = device_create($args[1] ?? '', $args[2] ?? '', $args[3] ?? '', $opt['uid'] ?? null, 'cli');
      say("Device $uid registered (disabled). Next: php tools/device.php issue $uid");
      break;

    case 'issue': case 'rotate':
      $uid = $args[1] ?? '';
      $have = (int)val($pdo, 'SELECT cred_version FROM devices WHERE device_uid = ?', [$uid]);
      if ($cmd === 'issue' && $have) { say("$uid already has a credential (v$have). Use: rotate $uid"); exit(1); }
      $c = device_issue_credential($uid, 'cli');
      say();
      say("  Device      : $uid");
      say("  Credential  : {$c['secret']}");
      say("  Version     : v{$c['version']}   fingerprint {$c['fingerprint']}   status {$c['status']}");
      say();
      say('Shown once. Install it in the device firmware (secure storage / NVS), never in a browser, a repository or chat.');
      if ($c['status'] !== 'active') say("Then enable the device: php tools/device.php enable $uid");
      break;

    case 'enable': case 'disable': case 'revoke':
      $st = ['enable' => 'active', 'disable' => 'disabled', 'revoke' => 'revoked'][$cmd];
      $ok = device_set_status($args[1] ?? '', $st, $opt['reason'] ?? ($st === 'active' ? '' : 'set from the command line'), 'cli');
      say($ok ? 'Device ' . $args[1] . " is now $st." : 'Nothing changed (already ' . $st . ').');
      break;

    case 'seed-sim':
      if (!dev_mode()) { say('Refused: simulated stations exist only in development mode (APP_ENV=development).'); exit(1); }
      if (!station_by_code($pdo, 'SIM-01')) station_create('SIM-01', 'Simulated bin (development)', 'Bin simulator', true, 'cli');
      /* Phase 4: simulated stations created before migration 004 get the simulator's calibration (never a physical station) */
      $pdo->prepare('UPDATE compartments m JOIN stations s ON s.id = m.station_id SET m.empty_distance_cm = ?, m.full_distance_cm = ? WHERE s.is_simulated = 1 AND m.empty_distance_cm IS NULL')->execute(SIM_CALIBRATION);
      foreach (['bin_controller' => ['sim-esp32-01', 'Simulated ESP32'], 'camera_kiosk' => ['sim-kiosk-01', 'Simulated camera kiosk']] as $t => [$uid, $name]) {
        if (!val($pdo, 'SELECT 1 FROM devices WHERE device_uid = ?', [$uid])) device_create('SIM-01', $t, $name, $uid, 'cli');
        if (device_master_key() !== null && !(int)val($pdo, 'SELECT cred_version FROM devices WHERE device_uid = ?', [$uid])) device_issue_credential($uid, 'cli');
        if ((int)val($pdo, 'SELECT cred_version FROM devices WHERE device_uid = ?', [$uid])) device_set_status($uid, 'active', '', 'cli');
      }
      say('Simulated station SIM-01 with sim-esp32-01 and sim-kiosk-01 is ready for the bin simulator (credentials are not shown;');
      say('the simulator acts as these devices on the server side). For signed test requests use: rotate sim-esp32-01');
      if (device_master_key() === null) say('Note: DEVICE_CRED_KEY is not set, so the simulated devices have no credential and stay disabled. Run keygen first.');
      break;

    default:
      say('usage: php tools/device.php keygen | list | station-add CODE "Name" | add STATION bin_controller|camera_kiosk "Name" [--uid=..] | issue UID | rotate UID | enable|disable|revoke UID [--reason=..] | seed-sim');
      exit(1);
  }
} catch (LedgerError $e) { say('Refused: ' . $e->getMessage()); exit(1); }
