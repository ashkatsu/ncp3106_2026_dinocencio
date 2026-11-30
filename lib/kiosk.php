<?php
/* Phase 5: camera kiosk. Included by kiosk.php and kiosk_api.php (after config.php).

   TRUST MODEL
   * The kiosk browser holds NO device credential and NO user login. An administrator pairs the screen once with an active
     camera_kiosk device of a station (kiosk_pair); the browser then keeps a kiosk-only PHP session (no uid, so no portal page
     opens in it). Every request re-reads the device and its station: Disable / Revoke on "Stations and devices" stops the
     kiosk at once. Simulated kiosks work only in development mode, like device_api.php.
   * The browser sends only camera FRAMES. The server runs the Roboflow model itself (inference_run), judges every frame,
     and keeps the stability window in its own session. Only after KIOSK_STABLE_FRAMES consecutive frames that each show
     exactly one confident item of the same class does it call disposal_classify_backend(): the Phase 3 path that maps the
     label, checks the compartment (fail closed), queues the open command and moves the session on. A label, a category or a
     confidence sent by the browser is never read.
   * Classification never pays points. Points still need the trusted deposit verification + lid-closed evidence (Phase 3).
   * Frames that are empty, show several items, are not confident enough, or arrive while the inference server is down do NOT
     use up the session's classify attempts; the detection deadline (Phase 3 setting, default 60 s) ends the session safely.
     A stable result that the backend refuses (unknown label, low confidence, ambiguous) DOES count as an attempt. */

require_once dirname(__DIR__) . '/inference_config.php';

const KIOSK_STABLE_FRAMES = 3;        /* consecutive frames that must agree before the item is accepted */
const KIOSK_SAME_OBJECT_IOU = 0.6;    /* two boxes overlapping this much are one object seen twice, not two items */
const KIOSK_MIN_FRAME_GAP = 0.15;     /* seconds between frames (same light rate limit as infer_api.php) */
const KIOSK_HEARTBEAT_SECONDS = 5;
const KIOSK_SHOW_ENDED_SECONDS = 10;  /* how long the kiosk keeps showing a finished session's outcome */
const KIOSK_FAULTS = ['camera_disconnected', 'camera_error', 'no_camera', 'inference_unavailable'];

function kiosk_out($arr, $http = 200) { http_response_code($http); echo json_encode($arr); exit; }

/* ---------- pairing ---------- */
function kiosk_pairable($pdo) {
  return rows($pdo, "SELECT d.id, d.device_uid, d.name, d.is_simulated, s.code station_code, s.name station_name FROM devices d JOIN stations s ON s.id = d.station_id
                     WHERE d.device_type = 'camera_kiosk' AND d.status = 'active' AND s.status = 'active'" . (dev_mode() ? '' : ' AND d.is_simulated = 0') . ' ORDER BY s.code, d.device_uid');
}
/* administrator (already checked by the caller, with CSRF) pairs THIS browser; the admin login on it ends */
function kiosk_pair($pdo, array $admin, $deviceUid) {
  $d = null; foreach (kiosk_pairable($pdo) as $r) if ($r['device_uid'] === (string)$deviceUid) $d = $r;
  if (!$d) return false;
  audit('kiosk_paired', 'device', $d['device_uid'], ['station' => $d['station_code']], (int)$admin['id']);
  session_reset_login(['kiosk' => ['id' => (int)$d['id'], 'uid' => $d['device_uid'], 'at' => time(), 'by' => (int)$admin['id']]]);
  return true;
}

/* the paired device, re-checked on every request -> [device row | null, refusal code | null] */
function kiosk_device($pdo) {
  $k = $_SESSION['kiosk'] ?? null;
  if (!is_array($k) || empty($k['id'])) return [null, 'not_paired'];
  if (time() - (int)$k['at'] > session_max_seconds()) { unset($_SESSION['kiosk']); return [null, 'pairing_expired']; }
  $d = rows($pdo, 'SELECT d.*, s.code station_code, s.name station_name, s.status station_status, s.is_simulated station_simulated FROM devices d JOIN stations s ON s.id = d.station_id WHERE d.id = ?', [(int)$k['id']])[0] ?? null;
  if (!$d || $d['device_uid'] !== $k['uid'] || $d['device_type'] !== 'camera_kiosk') return [null, 'not_paired'];
  if ($d['status'] !== 'active' || $d['station_status'] !== 'active' || ((int)$d['is_simulated'] && !dev_mode())) return [null, 'kiosk_disabled'];
  return [$d, null];
}

/* ---------- frame judgement (pure: detections in, verdict out) ---------- */
function kiosk_iou(array $a, array $b) {
  $ix = max(0, min($a['x'] + $a['width'] / 2, $b['x'] + $b['width'] / 2) - max($a['x'] - $a['width'] / 2, $b['x'] - $b['width'] / 2));
  $iy = max(0, min($a['y'] + $a['height'] / 2, $b['y'] + $b['height'] / 2) - max($a['y'] - $a['height'] / 2, $b['y'] - $b['height'] / 2));
  $u = $a['width'] * $a['height'] + $b['width'] * $b['height'] - $ix * $iy;
  return $u > 0 ? $ix * $iy / $u : 0;
}
/* $dets: inference_run() detections (already >= CONFIDENCE_THRESHOLD, sorted). Every remaining box counts as an item, except a
   box that mostly overlaps a stronger one (the same object detected twice). */
function kiosk_judge(array $dets, $minConf) {
  $objects = [];
  foreach ($dets as $d) { foreach ($objects as $o) if (kiosk_iou($o, $d) > KIOSK_SAME_OBJECT_IOU) continue 2; $objects[] = $d; }
  if (!$objects) return ['verdict' => 'none'];
  if (count($objects) > 1) return ['verdict' => 'multiple', 'items' => count($objects)];
  $top = $objects[0];
  if ($top['confidence'] < $minConf) return ['verdict' => 'low_confidence', 'label' => $top['label'], 'confidence' => $top['confidence']];
  return ['verdict' => 'candidate', 'label' => $top['label'], 'confidence' => $top['confidence'], 'category' => classification_category($top['label'])];
}

/* ---------- state for the kiosk screen ---------- */
function kiosk_inference(array &$k, $force = false) {
  if ($force || empty($k['inf']) || time() - (int)$k['inf']['t'] >= 10) $k['inf'] = ['t' => time()] + inference_status(inference_config());
  return $k['inf'];
}
/* the station's running session, or the one that ended in the last few seconds (so the screen can show the outcome) */
function kiosk_session($pdo, $stationId) {
  $s = rows($pdo, 'SELECT reference, state, label, category, points_awarded, end_reason, classify_attempts, TIMESTAMPDIFF(SECOND, NOW(), deadline_at) secs_left,
                   (ended_at IS NOT NULL AND ended_at < DATE_SUB(NOW(), INTERVAL ? SECOND)) old
                   FROM disposal_sessions WHERE station_id = ? ORDER BY id DESC LIMIT 1', [KIOSK_SHOW_ENDED_SECONDS, (int)$stationId])[0] ?? null;
  if (!$s || (int)$s['old']) return null;
  $c = $s['category'] && isset(CATS[$s['category']]) ? CATS[$s['category']] : null;
  return ['ref' => $s['reference'], 'state' => $s['state'], 'final' => in_array($s['state'], DS_FINAL, true), 'detect' => $s['state'] === 'AWAITING_DETECTION',
    'category' => $s['category'], 'category_name' => $c['name'] ?? null, 'led' => $c['led'] ?? null, 'color' => $c['color'] ?? null,
    'secs_left' => $s['secs_left'] === null ? null : max(0, (int)$s['secs_left']), 'end_reason' => $s['end_reason'],
    'points' => $s['state'] === 'COMPLETED' ? (int)$s['points_awarded'] : null, 'attempts' => (int)$s['classify_attempts']];
}
/* $cam: what the browser reports about its camera (live | off | starting | disconnected | error | none) */
function kiosk_state($pdo, array $dev, $cam) {
  $k = &$_SESSION['kiosk'];
  $inf = kiosk_inference($k);
  $faults = [];
  if (in_array($cam, ['disconnected', 'error', 'none'], true)) $faults[] = ['disconnected' => 'camera_disconnected', 'error' => 'camera_error', 'none' => 'no_camera'][$cam];
  if ($inf['state'] !== 'ready') $faults[] = 'inference_unavailable';
  $fs = implode(',', $faults);
  /* heartbeat through the Phase 3 device path: last_heartbeat_at, fault_status, fault events in the evidence trail, timeouts swept */
  if (time() - (int)($k['hb'] ?? 0) >= KIOSK_HEARTBEAT_SECONDS || $fs !== ($k['hb_faults'] ?? '')) {
    device_dispatch($dev, ['op' => 'heartbeat', 'firmware' => 'kiosk-web', 'faults' => $faults]);
    $k['hb'] = time(); $k['hb_faults'] = $fs;
  }
  return ['ok' => true, 'station' => ['code' => $dev['station_code'], 'name' => $dev['station_name']],
    'inference' => ['state' => $inf['state'], 'message' => $inf['message']], 'max_side' => inference_config()['max_side'],
    'stable_frames' => KIOSK_STABLE_FRAMES, 'session' => kiosk_session($pdo, $dev['station_id'])];
}

/* ---------- one camera frame ---------- */
function kiosk_frame($pdo, array $dev, $b64) {
  $k = &$_SESSION['kiosk'];
  $now = microtime(true);
  if ($now - (float)($k['last_frame'] ?? 0) < KIOSK_MIN_FRAME_GAP) return [429, ['ok' => false, 'code' => 'too_fast', 'message' => 'Too many frames. Slow down.']];
  $k['last_frame'] = $now;

  $s = rows($pdo, 'SELECT reference, state FROM disposal_sessions WHERE active_station = ?', [(int)$dev['station_id']])[0] ?? null;
  if (!$s || $s['state'] !== 'AWAITING_DETECTION') { unset($k['win']); return [200, ['ok' => true, 'code' => 'not_detecting', 'detect' => false, 'message' => 'Not waiting for an item.']]; }
  $f = inference_frame($b64);
  if (is_string($f)) return [400, ['ok' => false, 'code' => 'bad_frame', 'message' => $f]];

  $cfg = inference_config();
  $r = inference_run($cfg, ...$f);
  if (!$r['ok']) {   /* a gap breaks stability; the session itself is untouched and times out if this persists */
    unset($k['win']); kiosk_inference($k, true);
    return [503, ['ok' => false, 'code' => 'inference_' . $r['state'], 'detect' => true, 'message' => 'Detection is unavailable right now. ' . $r['message']]];
  }
  $base = ['ok' => true, 'detect' => true, 'image' => $r['image'], 'detections' => $r['detections'], 'ms' => $r['ms']];
  $minConf = (setting_int('classify_min_confidence') ?? 60) / 100;
  $j = kiosk_judge($r['detections'], $minConf);
  if ($j['verdict'] !== 'candidate') {
    unset($k['win']);
    $msg = ['none' => 'Hold ONE item in front of the camera.',
            'multiple' => 'One item at a time, please. ' . ($j['items'] ?? 2) . ' items are in view.',
            'low_confidence' => 'Not sure what this is. Hold the item still, closer to the camera.'][$j['verdict']];
    return [200, $base + ['code' => $j['verdict'], 'message' => $msg]];
  }

  $key = strtolower($j['label']);
  $w = $k['win'] ?? null;
  $w = ($w && $w['ref'] === $s['reference'] && $w['key'] === $key) ? ['n' => $w['n'] + 1, 'min' => min($w['min'], $j['confidence'])] + $w
                                                                   : ['ref' => $s['reference'], 'key' => $key, 'n' => 1, 'min' => $j['confidence']];
  $k['win'] = $w;
  $guess = $j['category'] ? CATS[$j['category']]['name'] : null;
  if ($w['n'] < KIOSK_STABLE_FRAMES)
    return [200, $base + ['code' => 'stabilizing', 'frames' => $w['n'], 'needed' => KIOSK_STABLE_FRAMES, 'guess' => $guess,
                          'message' => ($guess ? 'Looks like ' . $guess . '. ' : 'Checking the item. ') . 'Hold still...']];

  /* stable: hand it to the Phase 3 backend classification (label mapping, availability, open command). Every other box of the
     frame goes along as a candidate so the backend's ambiguity check sees a second class on the same object. */
  unset($k['win']);
  $cands = array_map(fn($d) => ['label' => $d['label'], 'confidence' => $d['confidence']], array_slice($r['detections'], 1));
  try {
    $res = disposal_classify_backend((int)$dev['station_id'], $s['reference'], $j['label'], $w['min'], $cands);
    /* left operand wins in a PHP array union: the overrides come first */
    return [200, ['code' => 'accepted', 'detect' => false, 'category' => $res['session']['category'] ?? null, 'message' => $res['message']] + $base];
  } catch (DeviceError $e) {
    $final = !empty($e->extra['final']) || in_array($e->codeName, ['session_ended', 'invalid_state', 'already_classified', 'compartment_unavailable'], true);
    return [200, ['code' => $e->codeName, 'detect' => !$final, 'message' => $e->getMessage()] + array_intersect_key($e->extra, ['attempts_left' => 1, 'basis' => 1]) + $base];
  }
}
