<?php
/* Phase 3: device registry and device authentication (ESP32 bin controllers, camera kiosks). Included by config.php.

   IDENTITY. Every physical or simulated device has its own row in `devices`: a public identifier (device_uid), a type
   (bin_controller | camera_kiosk), the station it belongs to, a physical/simulated flag and a status (active | disabled | revoked).

   CREDENTIAL. Each device has its own random-looking 64-character secret. It is DERIVED on the server:
       secret = HMAC-SHA256( DEVICE_CRED_KEY, "segbin-device-credential|v1|<device_uid>|<cred_version>|<cred_salt>" )
   DEVICE_CRED_KEY is a server master key (>= 32 random bytes, in .env / the environment, never in the database or Git).
   The database stores only the version, a random per-issue salt and a short fingerprint, so a copy of the database alone
   cannot be used to impersonate a device. Rotation = new version + new salt (the old secret stops working at once).
   The secret is printed ONCE by tools/device.php on the server console. It is never sent to a browser or to JavaScript.

   REQUEST SIGNING (every device request, HTTP POST with a JSON body):
       X-Segbin-Device:    <device_uid>
       X-Segbin-Timestamp: <unix seconds>            (must be within DEVICE_CLOCK_SKEW seconds of the server clock)
       X-Segbin-Nonce:     <16-64 chars [A-Za-z0-9_-]> (never reused by that device; remembered by the server)
       X-Segbin-Signature: hex( HMAC-SHA256( secret, "SEGBIN-HMAC-SHA256\n<device_uid>\n<timestamp>\n<nonce>\n" + hex(SHA256(body)) ) )
   The body itself contains the operation ("op"), so one signature cannot be reused for another operation, and the nonce makes
   every signature single-use (replay protection). Over plain HTTP the signature still prevents forging and replaying requests,
   but NOT eavesdropping (see docs/HARDWARE_INTEGRATION.md, security limitations). */

class DeviceError extends RuntimeException {
  public $codeName; public $http; public $extra;
  function __construct($codeName, $http, $message, $extra = []) { parent::__construct($message); $this->codeName = $codeName; $this->http = $http; $this->extra = $extra; }
}

const DEVICE_TYPES = ['bin_controller' => 'ESP32 bin controller', 'camera_kiosk' => 'Camera kiosk'];
const DEVICE_STATUSES = ['active' => ['Active', 'ok'], 'disabled' => ['Disabled', 'warn'], 'revoked' => ['Revoked', 'bad']];
const DEVICE_CLOCK_SKEW = 120;          /* seconds */
const DEVICE_NONCE_KEEP = 900;          /* seconds a nonce is remembered (must be > 2 x DEVICE_CLOCK_SKEW) */
function device_rate_limit() { return max(30, min(6000, (int)env_val('DEVICE_RATE_PER_MINUTE', '240'))); }   /* requests per device per minute */
const DEVICE_AUTH_FAILS = 30;           /* failed authentications per client address per 5 minutes before 429 */

/* master key: 64 hex characters (32 bytes) or longer. null = not configured (device authentication then fails closed) */
function device_master_key() {
  $k = trim((string)env_val('DEVICE_CRED_KEY', ''));
  if (preg_match('/^[0-9a-fA-F]{64,128}$/', $k)) return hex2bin($k);
  return null;
}
function device_secret(array $d) {
  $mk = device_master_key();
  if ($mk === null) throw new DeviceError('server_not_configured', 503, 'Device authentication is not configured on the server (DEVICE_CRED_KEY).');
  return hash_hmac('sha256', 'segbin-device-credential|v1|' . $d['device_uid'] . '|' . (int)$d['cred_version'] . '|' . $d['cred_salt'], $mk);
}
function device_fingerprint($secret) { return substr(hash('sha256', 'fp|' . $secret), 0, 16); }
function device_canonical($uid, $ts, $nonce, $body) { return "SEGBIN-HMAC-SHA256\n" . $uid . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body); }
function device_sign($secret, $uid, $ts, $nonce, $body) { return hash_hmac('sha256', device_canonical($uid, $ts, $nonce, $body), $secret); }

function normalize_device_uid($v) { $v = trim((string)$v); return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{2,39}$/', $v) ? $v : null; }

/* ---------- authentication of one HTTP request (device_api.php). Returns the device row joined with its station. ---------- */
function device_authenticate($body) {
  global $pdo;
  $ipBucket = 'devauth:' . sha1(client_ip());
  /* Failed authentications are counted per client address. Over the limit, failures get 429 instead of 401 (less work and
     less log noise for a flood). A CORRECTLY signed request is never refused because of other clients' failures, so a
     neighbour on the same network (or Docker's single gateway address) cannot lock the bins out. Guessing a 256-bit key is
     not feasible either way. */
  $fail = function ($code, $http, $msg, $extra = []) use ($pdo, $ipBucket) {
    if (throttle_count($pdo, $ipBucket, 300) >= DEVICE_AUTH_FAILS) throw new DeviceError('rate_limited', 429, 'Too many failed device authentications from this address. Wait a few minutes.');
    throttle_hit($pdo, $ipBucket); throw new DeviceError($code, $http, $msg, $extra);
  };

  $uid = normalize_device_uid($_SERVER['HTTP_X_SEGBIN_DEVICE'] ?? '');
  $ts = (string)($_SERVER['HTTP_X_SEGBIN_TIMESTAMP'] ?? '');
  $nonce = (string)($_SERVER['HTTP_X_SEGBIN_NONCE'] ?? '');
  $sig = strtolower((string)($_SERVER['HTTP_X_SEGBIN_SIGNATURE'] ?? ''));
  if ($uid === null || !preg_match('/^\d{9,11}$/', $ts) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) || !preg_match('/^[0-9a-f]{64}$/', $sig))
    $fail('auth_failed', 401, 'Missing or malformed authentication headers.');

  $d = rows($pdo, 'SELECT d.*, s.code station_code, s.status station_status, s.is_simulated station_simulated FROM devices d JOIN stations s ON s.id = d.station_id WHERE d.device_uid = ?', [$uid])[0] ?? null;
  if (!$d || (int)$d['cred_version'] === 0 || $d['cred_salt'] === null) $fail('auth_failed', 401, 'Device authentication failed.');
  $expect = device_sign(device_secret($d), $d['device_uid'], $ts, $nonce, $body);
  if (!hash_equals($expect, $sig)) $fail('auth_failed', 401, 'Device authentication failed.');

  /* from here the caller holds the device secret */
  $now = time();
  if (abs($now - (int)$ts) > DEVICE_CLOCK_SKEW) throw new DeviceError('stale_timestamp', 401, 'Request timestamp is outside the allowed window. Synchronise the clock with server_time and sign again.');
  if ($d['status'] === 'revoked') throw new DeviceError('device_revoked', 403, 'This device credential was revoked.');
  if ($d['status'] !== 'active') throw new DeviceError('device_disabled', 403, 'This device is disabled. An administrator must enable it.');
  if ((int)$d['is_simulated'] && !dev_mode()) throw new DeviceError('simulated_device_disabled', 403, 'Simulated devices only work in development mode.');
  if ((int)$d['is_simulated'] !== (int)$d['station_simulated']) throw new DeviceError('device_station_mismatch', 403, 'Simulated devices belong to simulated stations only (and physical to physical).');

  /* replay protection: the nonce is stored once; a second request with it is refused even inside the time window */
  try { $pdo->prepare('INSERT INTO device_nonces (device_id, nonce) VALUES (?,?)')->execute([(int)$d['id'], $nonce]); }
  catch (PDOException $e) { if (is_duplicate($e)) throw new DeviceError('replayed', 409, 'This request (nonce) was already used.'); throw $e; }

  /* rate limit per device: fixed one-minute window, counted atomically in the device row */
  $w = intdiv($now, 60);
  $pdo->prepare('UPDATE devices SET rate_count = IF(rate_window = ?, rate_count + 1, 1), rate_window = ?, last_seen_at = NOW(), last_ip = ? WHERE id = ?')->execute([$w, $w, client_ip(), (int)$d['id']]);
  if ((int)val($pdo, 'SELECT rate_count FROM devices WHERE id = ?', [(int)$d['id']]) > device_rate_limit()) throw new DeviceError('rate_limited', 429, 'Too many requests from this device. Slow down (poll at most about once per second).');
  return $d;
}

/* ---------- registry (administrators / CLI). Every change is audited in the same transaction. ---------- */
function station_by_code($pdo, $code) { return rows($pdo, 'SELECT * FROM stations WHERE code = ?', [(string)$code])[0] ?? null; }

function station_create($code, $name, $location, $simulated, $actorLabel = null) {
  $code = strtoupper(trim((string)$code)); $name = trim((string)$name); $location = trim((string)$location);
  if (!preg_match('/^[A-Z0-9][A-Z0-9-]{1,29}$/', $code)) throw new LedgerError('Station code: 2 to 30 letters, digits or "-" (for example ST-01).');
  if (strlen($name) < 2 || strlen($name) > 100) throw new LedgerError('Station name: 2 to 100 characters.');
  if ($simulated && !dev_mode()) throw new LedgerError('Simulated stations can only be created in development mode.');
  if (!$simulated && strncmp($code, 'SIM', 3) === 0) throw new LedgerError('Codes starting with SIM are reserved for simulated stations.');
  if ($simulated && strncmp($code, 'SIM', 3) !== 0) throw new LedgerError('Simulated station codes must start with SIM.');
  try {
    return tx(function ($pdo) use ($code, $name, $location, $simulated, $actorLabel) {
      $pdo->prepare('INSERT INTO stations (code, name, location, is_simulated) VALUES (?,?,?,?)')->execute([$code, $name, substr($location, 0, 150), $simulated ? 1 : 0]);
      $id = (int)$pdo->lastInsertId();
      /* servo mapping is NOT assumed: left empty until the hardware team confirms it. Ultrasonic calibration likewise stays
         empty for physical stations (measured on the real bin); simulated stations get the simulator's made-up values. */
      foreach (array_keys(CATS) as $cat)
        $pdo->prepare('INSERT INTO compartments (station_id, category, empty_distance_cm, full_distance_cm) VALUES (?,?,?,?)')
            ->execute([$id, $cat, $simulated ? SIM_CALIBRATION[0] : null, $simulated ? SIM_CALIBRATION[1] : null]);
      audit_tx('station_created', 'station', $code, ['name' => $name, 'simulated' => $simulated ? 1 : 0], null, $actorLabel);
      return $id;
    });
  } catch (PDOException $e) { if (is_duplicate($e)) throw new LedgerError('A station with that code already exists.'); throw $e; }
}

function device_create($stationCode, $type, $name, $uid = null, $actorLabel = null) {
  global $pdo;
  if (!isset(DEVICE_TYPES[$type])) throw new LedgerError('Device type: bin_controller or camera_kiosk.');
  $name = trim((string)$name);
  if (strlen($name) < 2 || strlen($name) > 100) throw new LedgerError('Device name: 2 to 100 characters.');
  $st = station_by_code($pdo, $stationCode);
  if (!$st) throw new LedgerError('Unknown station.');
  if ((int)$st['is_simulated'] && !dev_mode()) throw new LedgerError('Simulated stations can only be changed in development mode.');
  if ($uid === null || $uid === '') $uid = ((int)$st['is_simulated'] ? 'sim-' : '') . ($type === 'bin_controller' ? 'esp32-' : 'kiosk-') . bin2hex(random_bytes(4));
  $uid = normalize_device_uid($uid);
  if ($uid === null) throw new LedgerError('Device id: 3 to 40 letters, digits, "_", "." or "-".');
  if ((int)$st['is_simulated'] !== (strncmp($uid, 'sim-', 4) === 0 ? 1 : 0)) throw new LedgerError('Device ids of simulated stations start with "sim-"; physical device ids must not.');
  try {
    return tx(function ($pdo) use ($st, $type, $name, $uid, $actorLabel) {
      $pdo->prepare("INSERT INTO devices (device_uid, name, device_type, station_id, is_simulated, status, created_by) VALUES (?,?,?,?,?, 'disabled', ?)")
          ->execute([$uid, $name, $type, (int)$st['id'], (int)$st['is_simulated'], (int)($_SESSION['uid'] ?? 0) ?: null]);
      audit_tx('device_registered', 'device', $uid, ['station' => $st['code'], 'type' => $type, 'simulated' => (int)$st['is_simulated']], null, $actorLabel);
      return $uid;
    });
  } catch (PDOException $e) { if (is_duplicate($e)) throw new LedgerError('A device with that id already exists.'); throw $e; }
}

/* issue the first credential or rotate it. Returns the secret: print it ONCE (CLI only), never store or log it.
   A revoked device becomes 'disabled' with the new credential: an administrator enables it after installing the secret. */
function device_issue_credential($uid, $actorLabel = 'cli') {
  if (device_master_key() === null) throw new LedgerError('DEVICE_CRED_KEY is not configured. Generate one with: php tools/device.php keygen');
  return tx(function ($pdo) use ($uid, $actorLabel) {
    $d = rows($pdo, 'SELECT * FROM devices WHERE device_uid = ? FOR UPDATE', [$uid])[0] ?? null;
    if (!$d) throw new LedgerError('Unknown device.');
    if ((int)$d['is_simulated'] && !dev_mode()) throw new LedgerError('Simulated devices can only be changed in development mode.');
    $d['cred_version'] = (int)$d['cred_version'] + 1; $d['cred_salt'] = bin2hex(random_bytes(16));
    $secret = device_secret($d);
    $status = $d['status'] === 'revoked' ? 'disabled' : $d['status'];
    $pdo->prepare('UPDATE devices SET cred_version = ?, cred_salt = ?, cred_fingerprint = ?, cred_issued_at = NOW(), status = ? WHERE id = ?')
        ->execute([$d['cred_version'], $d['cred_salt'], device_fingerprint($secret), $status, (int)$d['id']]);
    $pdo->prepare('DELETE FROM device_nonces WHERE device_id = ?')->execute([(int)$d['id']]);
    audit_tx((int)$d['cred_version'] === 1 ? 'device_credential_issued' : 'device_credential_rotated', 'device', $uid,
      ['version' => (int)$d['cred_version'], 'fingerprint' => device_fingerprint($secret), 'status' => $status], null, $actorLabel);
    return ['secret' => $secret, 'version' => (int)$d['cred_version'], 'fingerprint' => device_fingerprint($secret), 'status' => $status];
  });
}

/* active | disabled | revoked. Revocation is immediate and permanent for that credential (a new one needs a rotation). */
function device_set_status($uid, $status, $reason, $actorLabel = null) {
  if (!isset(DEVICE_STATUSES[$status])) throw new LedgerError('Unknown device status.');
  $reason = trim((string)$reason);
  if ($status !== 'active' && strlen($reason) < 3) throw new LedgerError('Give a reason (at least 3 characters).');
  return tx(function ($pdo) use ($uid, $status, $reason, $actorLabel) {
    $d = rows($pdo, 'SELECT * FROM devices WHERE device_uid = ? FOR UPDATE', [$uid])[0] ?? null;
    if (!$d) throw new LedgerError('Unknown device.');
    if ((int)$d['is_simulated'] && !dev_mode()) throw new LedgerError('Simulated devices can only be changed in development mode.');
    if ($d['status'] === $status) return false;
    if ($d['status'] === 'revoked' && $status === 'active') throw new LedgerError('A revoked credential cannot be re-enabled. Issue a new credential (tools/device.php rotate), then enable the device.');
    if ($status === 'active' && (int)$d['cred_version'] === 0) throw new LedgerError('Issue a credential first (tools/device.php issue ' . $uid . ').');
    $pdo->prepare('UPDATE devices SET status = ?, revoked_at = IF(? = \'revoked\', NOW(), revoked_at) WHERE id = ?')->execute([$status, $status, (int)$d['id']]);
    if ($status === 'revoked') $pdo->prepare('DELETE FROM device_nonces WHERE device_id = ?')->execute([(int)$d['id']]);
    audit_tx('device_' . $status, 'device', $uid, ['from' => $d['status'], 'reason' => substr($reason, 0, 200)], null, $actorLabel);
    return true;
  });
}

