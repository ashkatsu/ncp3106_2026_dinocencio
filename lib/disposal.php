<?php
/* Phase 3: server-controlled disposal sessions, the hardware command queue, deposit verification and earning.
   Included by config.php. Entry points: device_dispatch() (device_api.php and the development simulator), disposal_review()
   (administrators), disposal_classify_backend() (server-side inference, Phase 5), disposal_housekeeping() (scheduler).

   RULES
   * Every change happens inside ONE transaction that first locks the station row (SELECT ... FOR UPDATE). Everything that
     touches a station is therefore serialised: two taps, a classification racing a timeout, two acknowledgements of the same
     command, or two finalisations can never interleave. Lock order: station -> session -> command/compartment -> user.
   * One active session per station and per student: disposal_sessions.active_station / active_user are UNIQUE (database).
   * Every transition is checked against DS_TRANSITIONS and written to the append-only disposal_events table.
   * An RFID tap only identifies the student (it does not log anyone in to the website, open a compartment or pay points).
   * Opening requires a backend-mapped classification AND an established compartment availability (fail closed).
   * Points are paid exactly once, only from FINALIZING, only when a TRUSTED deposit verification exists and the compartment
     was confirmed closed by position evidence. Physical verification sources are recorded but NOT trusted until the hardware
     team has implemented and tested one (PHYSICAL_VERIFICATION_TRUSTED is empty). Real accounts therefore cannot earn yet;
     simulated sessions (development mode only) exercise the complete path.
   * Uncertain physical states (open/close not confirmed, conflicting reports, restart with unknown lid position) go to
     NEEDS_REVIEW, which keeps the station blocked until an administrator has inspected it. No automatic penalties, ever. */

const DS_ACTIVE = ['RFID_VALIDATED', 'AWAITING_DETECTION', 'ITEM_CLASSIFIED', 'CHECKING_AVAILABILITY', 'OPEN_REQUESTED', 'AWAITING_DEPOSIT', 'CLOSE_REQUESTED', 'FINALIZING', 'NEEDS_REVIEW'];
const DS_FINAL = ['COMPLETED', 'REJECTED', 'CANCELLED', 'EXPIRED', 'FAILED'];
const DS_TRANSITIONS = [
  'RFID_VALIDATED'        => ['AWAITING_DETECTION'],
  'AWAITING_DETECTION'    => ['ITEM_CLASSIFIED', 'REJECTED', 'CANCELLED', 'EXPIRED', 'FAILED'],
  'ITEM_CLASSIFIED'       => ['CHECKING_AVAILABILITY'],
  'CHECKING_AVAILABILITY' => ['OPEN_REQUESTED', 'REJECTED'],
  'OPEN_REQUESTED'        => ['AWAITING_DEPOSIT', 'CANCELLED', 'FAILED', 'NEEDS_REVIEW'],
  'AWAITING_DEPOSIT'      => ['CLOSE_REQUESTED', 'FAILED', 'NEEDS_REVIEW'],
  'CLOSE_REQUESTED'       => ['FINALIZING', 'NEEDS_REVIEW'],
  'FINALIZING'            => ['COMPLETED', 'EXPIRED', 'CANCELLED'],
  'NEEDS_REVIEW'          => ['FINALIZING', 'FAILED'],   /* administrator decision only (disposal_review) */
];
const DS_LABELS = [
  'RFID_VALIDATED' => ['Card validated', ''], 'AWAITING_DETECTION' => ['Waiting for the item', 'warn'], 'ITEM_CLASSIFIED' => ['Item classified', ''],
  'CHECKING_AVAILABILITY' => ['Checking the compartment', ''], 'OPEN_REQUESTED' => ['Opening requested', 'warn'], 'AWAITING_DEPOSIT' => ['Waiting for the deposit', 'warn'],
  'CLOSE_REQUESTED' => ['Closing requested', 'warn'], 'FINALIZING' => ['Finalising', ''], 'COMPLETED' => ['Completed', 'ok'], 'REJECTED' => ['Rejected', 'bad'],
  'CANCELLED' => ['Cancelled', ''], 'EXPIRED' => ['Expired', ''], 'FAILED' => ['Failed (hardware)', 'bad'], 'NEEDS_REVIEW' => ['Needs review', 'bad'],
];

/* ---------- evidence sources ----------
   Lid position evidence (a sensor that sees the lid). A servo acknowledgement is NOT position evidence. */
const PHYSICAL_POSITION_SOURCES = ['limit_switch', 'hall_sensor', 'reed_switch', 'lid_sensor'];
/* Deposit verification sources the firmware may report. They are RECORDED as evidence. */
const PHYSICAL_VERIFICATION_SOURCES = ['ir_break_beam', 'load_cell', 'weight_sensor', 'lid_sensor', 'camera'];
/* ...and the ones that count as proof of disposal. EMPTY until the hardware team has chosen, implemented and TESTED the
   physical verification sensor (a Phase 4/7 decision). Never add 'camera': camera-only verification is experimental. */
const PHYSICAL_VERIFICATION_TRUSTED = [];
/* Fill-level sources accepted from physical stations (Phase 4 computes these from the ultrasonic sensors). */
const PHYSICAL_AVAILABILITY_SOURCES = ['ultrasonic'];

/* backend-controlled label -> category mapping: the model's own category classes, plus the server's item list (ITEMS).
   A label that maps to two different categories is ambiguous and rejected. */
const CLASS_LABELS = ['biodegradable' => 'bio', 'bio' => 'bio', 'non-biodegradable' => 'non', 'non_biodegradable' => 'non', 'nonbiodegradable' => 'non',
  'residual' => 'non', 'recyclable' => 'rec', 'recyclables' => 'rec'];
function classification_category($label) {
  static $map = null;
  $k = strtolower(trim((string)$label));
  if ($k === '') return null;
  if (isset(CLASS_LABELS[$k])) return CLASS_LABELS[$k];
  if ($map === null) { $map = []; foreach (ITEMS as $i) { $n = strtolower($i[0]); $map[$n] = (isset($map[$n]) && $map[$n] !== $i[1]) ? false : $i[1]; } }
  $c = $map[$k] ?? null;
  return $c ?: null;
}

const DS_FLAGS = [
  'repeated_classification' => 'A second, different classification was submitted', 'wrong_station_event' => 'An event for this session came from another station',
  'simulated_source_on_physical' => 'A simulated classification/verification was sent for a physical session', 'verification_wrong_compartment' => 'Deposit reported in another compartment',
  'extra_deposit_event' => 'More than one deposit reported in one session', 'ack_conflict' => 'Conflicting acknowledgements for one command',
  'frequent_abandoned_sessions' => 'Student abandoned 3+ sessions in the last hour', 'cancel_requested' => 'Cancel requested while opening',
  'account_disabled_before_award' => 'Account was disabled before the earning', 'real_earning_disabled' => 'Real-account earning is disabled (no trusted verification yet)',
  'late_ack' => 'Acknowledgement arrived after the command expired',
];

function ds_secs($k) { return (int)(setting_int('disposal_' . $k . '_seconds') ?? ['detect' => 60, 'open' => 20, 'deposit' => 30, 'close' => 20][$k]); }
function ds_ref() { $c = 'DS-'; for ($i = 0; $i < 10; $i++) $c .= CODE_ALPHABET[random_int(0, strlen(CODE_ALPHABET) - 1)]; return $c; }

/* refusals that must still COMMIT their evidence are RETURNED from the transaction and thrown afterwards by ds_run() */
function ds_refuse($code, $http, $msg, $extra = []) { return new DeviceError($code, $http, $msg, $extra); }
function ds_run(callable $fn) { $r = tx($fn); if ($r instanceof DeviceError) throw $r; return $r; }
function ds_need_type($dev, $type) { if ($dev['device_type'] !== $type) throw new DeviceError('wrong_device_type', 403, 'This operation is not allowed for a ' . $dev['device_type'] . '.'); }

function ds_log($pdo, $s, $stationId, $devId, $kind, $code, array $detail = [], $from = null, $to = null, $actorId = null) {
  $pdo->prepare('INSERT INTO disposal_events (session_id, station_id, device_id, actor_user_id, kind, code, from_state, to_state, detail) VALUES (?,?,?,?,?,?,?,?,?)')
      ->execute([$s ? (int)$s['id'] : null, $stationId, $devId, $actorId, substr($kind, 0, 20), substr($code, 0, 40), $from, $to, $detail ? json_encode($detail) : null]);
}
function ds_flag($pdo, array &$s, $flag, array $detail = [], $devId = null) {
  $set = array_filter(explode(',', $s['flags']));
  if (!in_array($flag, $set, true)) { $set[] = $flag; $s['flags'] = substr(implode(',', $set), 0, 255); $pdo->prepare('UPDATE disposal_sessions SET flags = ? WHERE id = ?')->execute([$s['flags'], (int)$s['id']]); }
  ds_log($pdo, $s, (int)$s['station_id'], $devId, 'flag', $flag, $detail);
}
/* the only place a session changes state */
function ds_move($pdo, array &$s, $to, $code, array $detail = [], $deadlineSecs = null, $devId = null, $actorId = null) {
  $from = $s['state'];
  if (!in_array($to, DS_TRANSITIONS[$from] ?? [], true)) throw new LogicException("invalid disposal transition $from -> $to");
  $final = in_array($to, DS_FINAL, true);
  $setReason = $final || $to === 'NEEDS_REVIEW';
  $sql = 'UPDATE disposal_sessions SET state = ?, state_at = NOW(), deadline_at = ' . ($deadlineSecs === null ? 'NULL' : 'DATE_ADD(NOW(), INTERVAL ' . (int)$deadlineSecs . ' SECOND)')
       . ($final ? ', active_station = NULL, active_user = NULL, ended_at = NOW()' : '') . ($setReason ? ', end_reason = ?' : '') . ' WHERE id = ? AND state = ?';
  $p = [$to]; if ($setReason) $p[] = substr($code, 0, 60); array_push($p, (int)$s['id'], $from);
  $st = $pdo->prepare($sql); $st->execute($p);
  if ($st->rowCount() !== 1) throw new RuntimeException('disposal session changed concurrently');
  $s['state'] = $to; if ($setReason) $s['end_reason'] = $code; if ($final) { $s['active_station'] = null; $s['active_user'] = null; }
  ds_log($pdo, $s, (int)$s['station_id'], $devId, 'transition', $code, $detail, $from, $to, $actorId);
}

function ds_lock_station($pdo, $stationId) {
  $st = rows($pdo, 'SELECT * FROM stations WHERE id = ? FOR UPDATE', [(int)$stationId])[0] ?? null;
  if (!$st) throw new DeviceError('unknown_station', 404, 'Station not found.');
  return $st;
}
function ds_session_sql($where) { return 'SELECT *, (deadline_at IS NOT NULL AND deadline_at <= NOW()) AS due FROM disposal_sessions WHERE ' . $where . ' FOR UPDATE'; }
function ds_active($pdo, $stationId) { return rows($pdo, ds_session_sql('active_station = ?'), [(int)$stationId])[0] ?? null; }
function ds_by_ref($pdo, $ref) { return rows($pdo, ds_session_sql('reference = ?'), [(string)$ref])[0] ?? null; }
function ds_command($pdo, $cmdId) { return $cmdId ? (rows($pdo, 'SELECT * FROM device_commands WHERE command_id = ? FOR UPDATE', [$cmdId])[0] ?? null) : null; }
/* what a device may show: no names, no balances. points only once the session has COMPLETED (for the bin's display) */
function ds_summary($s) {
  if (!$s) return null;
  $o = ['session_ref' => $s['reference'], 'state' => $s['state'], 'category' => $s['category']];
  if ($s['state'] === 'COMPLETED') $o['points'] = (int)$s['points_awarded'];
  return $o;
}

function ds_queue($pdo, array $s, $compartmentId, $action, $secs) {
  $id = 'C' . bin2hex(random_bytes(10));
  $pdo->prepare('INSERT INTO device_commands (command_id, station_id, session_id, compartment_id, action, once_key, expires_at) VALUES (?,?,?,?,?,?, DATE_ADD(NOW(), INTERVAL ? SECOND))')
      ->execute([$id, (int)$s['station_id'], (int)$s['id'], $compartmentId, $action, 'S' . (int)$s['id'] . ':' . $action, (int)$secs]);
  ds_log($pdo, $s, (int)$s['station_id'], null, 'command', 'queued_' . $action, ['command_id' => $id, 'compartment_id' => $compartmentId, 'expires_in_s' => (int)$secs]);
  return $id;
}
/* position evidence is accepted only from a lid sensor (physical) or from the simulator on a simulated station */
function ds_position_trusted($st, $position, $source) {
  if (!in_array($position, ['open', 'closed'], true)) return false;
  return (int)$st['is_simulated'] ? $source === 'simulated' : in_array($source, PHYSICAL_POSITION_SOURCES, true);
}
function ds_station_fault($pdo, $st, $text) { $pdo->prepare('UPDATE stations SET fault = ?, fault_at = NOW() WHERE id = ?')->execute([substr($text, 0, 255), (int)$st['id']]); }

/* ---------- timeouts (called at the start of every station operation, and by the scheduler) ----------
   Station already locked. Returns the station's active session after enforcing its deadline (or null). */
function ds_sweep($pdo, $st) {
  $pdo->prepare("UPDATE device_commands SET status = 'expired' WHERE station_id = ? AND status IN ('queued','delivered') AND expires_at <= NOW() AND session_id IS NULL")->execute([(int)$st['id']]);
  $s = ds_active($pdo, $st['id']);
  if (!$s || !(int)$s['due']) return $s;
  switch ($s['state']) {
    case 'AWAITING_DETECTION':
      ds_move($pdo, $s, 'EXPIRED', 'classification_timeout');
      ds_abandon_check($pdo, $s);
      break;
    case 'OPEN_REQUESTED':
      $c = ds_command($pdo, $s['open_command_id']);
      $pdo->prepare("UPDATE device_commands SET status = 'expired' WHERE id = ? AND status IN ('queued','delivered')")->execute([(int)$c['id']]);
      if ($c['status'] === 'queued') { ds_move($pdo, $s, 'FAILED', 'open_not_delivered', ['command_id' => $c['command_id'], 'note' => 'the bin never fetched the command: nothing was opened']); break; }
      /* delivered but never confirmed: the lid may be open. Ask the bin to close (it decides if that is safe) and block the station. */
      $close = ds_queue($pdo, $s, (int)$s['compartment_id'], 'close', ds_secs('close'));
      $pdo->prepare('UPDATE disposal_sessions SET close_command_id = ? WHERE id = ?')->execute([$close, (int)$s['id']]);
      ds_move($pdo, $s, 'NEEDS_REVIEW', 'open_ack_timeout', ['command_id' => $c['command_id'], 'recovery_close' => $close]);
      break;
    case 'AWAITING_DEPOSIT':
      $close = ds_queue($pdo, $s, (int)$s['compartment_id'], 'close', ds_secs('close'));
      $pdo->prepare("UPDATE disposal_sessions SET close_command_id = ?, close_reason = 'deposit_timeout' WHERE id = ?")->execute([$close, (int)$s['id']]);
      $s['close_command_id'] = $close; $s['close_reason'] = 'deposit_timeout';
      ds_move($pdo, $s, 'CLOSE_REQUESTED', 'deposit_timeout', ['command_id' => $close, 'deposit_verified' => (int)$s['deposit_verified']], ds_secs('close'));
      break;
    case 'CLOSE_REQUESTED':
      $c = ds_command($pdo, $s['close_command_id']);
      if ($c) $pdo->prepare("UPDATE device_commands SET status = 'expired' WHERE id = ? AND status IN ('queued','delivered')")->execute([(int)$c['id']]);
      ds_station_fault($pdo, $st, 'Close of ' . $s['reference'] . ' not confirmed in time: compartment may be open. Inspect before releasing.');
      ds_move($pdo, $s, 'NEEDS_REVIEW', 'close_ack_timeout', ['command_id' => $c['command_id'] ?? null, 'delivered' => $c && $c['delivered_at'] ? 1 : 0]);
      break;
  }
  return in_array($s['state'], DS_FINAL, true) ? null : $s;
}
/* informational only: never a penalty */
function ds_abandon_check($pdo, array &$s) {
  $n = (int)val($pdo, "SELECT COUNT(*) FROM disposal_sessions WHERE user_id = ? AND state IN ('EXPIRED','CANCELLED') AND ended_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)", [(int)$s['user_id']]);
  if ($n >= 3) ds_flag($pdo, $s, 'frequent_abandoned_sessions', ['in_last_hour' => $n]);
}

/* ---------- RFID tap ---------- */
function disposal_tap(array $dev, $rawUid) {
  ds_need_type($dev, 'bin_controller');
  $uid = normalize_uid($rawUid);
  if ($uid === null) throw new DeviceError('invalid_uid', 422, 'The card UID must be 4 to 32 letters or digits (separators ":" "-" and spaces are ignored).');
  return ds_run(function ($pdo) use ($dev, $uid) {
    $st = ds_lock_station($pdo, $dev['station_id']);
    $s = ds_sweep($pdo, $st);
    $uidRef = substr(hash('sha256', 'uid|' . $uid), 0, 12);   /* unknown cards are logged by a hash, not by their number */
    $refuse = function ($code, $http, $msg, $user = null) use ($pdo, $st, $dev, $uidRef) {
      ds_log($pdo, null, (int)$st['id'], (int)$dev['id'], 'tap', 'refused_' . $code, ['uid_hash' => $uidRef] + ($user ? ['user_id' => (int)$user['id']] : []));
      return ds_refuse($code, $http, $msg);
    };
    if ($st['status'] !== 'active') return $refuse('station_disabled', 503, 'This bin is disabled.');
    $card = rows($pdo, 'SELECT * FROM cards WHERE rfid = ?', [$uid])[0] ?? null;
    $user = rows($pdo, 'SELECT * FROM users WHERE rfid = ?', [$uid])[0] ?? null;
    if (!$card && !$user) return $refuse('card_not_registered', 404, 'Card not registered.');
    $sim = (int)($user['is_simulated'] ?? $card['is_simulated']);
    if ($sim !== (int)$st['is_simulated']) return $refuse('card_not_allowed_here', 403, $sim ? 'Simulated cards only work at simulated stations.' : 'Real cards do not work at simulated stations.', $user);
    if ($card && $card['status'] !== 'active') return $refuse('card_inactive', 403, 'This card is not active.', $user);
    if (!$user) return $refuse('card_not_registered', 404, 'This card has no account yet. Create the account first.');
    if ($user['status'] !== 'active') return $refuse('account_disabled', 403, 'This account is disabled.', $user);
    if ($user['role'] !== 'student') return $refuse('not_a_student', 403, 'Only student cards can make deposits.', $user);
    if ($s) {
      if ((int)$s['user_id'] === (int)$user['id']) { ds_log($pdo, $s, (int)$st['id'], (int)$dev['id'], 'tap', 'repeated_tap'); return ['code' => 'session_active', 'message' => 'Your session is already running.', 'session' => ds_summary($s)]; }
      return $refuse('busy', 409, 'The bin is busy with another student. Please wait.', $user);
    }
    if ($st['fault'] !== '') return $refuse('station_fault', 503, 'This bin needs to be checked by an administrator.', $user);
    $ref = ds_ref();
    try {
      $pdo->prepare("INSERT INTO disposal_sessions (reference, station_id, user_id, card_uid, is_simulated, state, active_station, active_user, state_at) VALUES (?,?,?,?,?, 'RFID_VALIDATED', ?, ?, NOW())")
          ->execute([$ref, (int)$st['id'], (int)$user['id'], $uid, $sim, (int)$st['id'], (int)$user['id']]);
    } catch (PDOException $e) {
      if (is_duplicate($e, 'ds_active_user')) return $refuse('session_active_elsewhere', 409, 'You already have a session at another bin. Finish it first.', $user);
      if (is_duplicate($e, 'ds_active_station')) return $refuse('busy', 409, 'The bin is busy. Please wait.', $user);
      throw $e;
    }
    $s = ds_by_ref($pdo, $ref);
    ds_log($pdo, $s, (int)$st['id'], (int)$dev['id'], 'transition', 'card_validated', ['user_id' => (int)$user['id'], 'simulated' => $sim], null, 'RFID_VALIDATED');
    ds_move($pdo, $s, 'AWAITING_DETECTION', 'awaiting_item', [], ds_secs('detect'), (int)$dev['id']);
    $first = preg_split('/\s+/', trim($user['full_name']))[0] ?? '';
    return ['code' => 'session_started', 'message' => 'Hello, ' . $first . '. Show your item to the camera.', 'session' => ds_summary($s)];
  });
}

/* ---------- classification ----------
   Device API: only SIMULATED classifications from a simulated camera kiosk (development). A production label must come from
   the server's own inference result (disposal_classify_backend, Phase 5), never from a label sent by a browser or device. */
function disposal_classify(array $dev, array $in) {
  ds_need_type($dev, 'camera_kiosk');
  if (($in['source'] ?? '') !== 'simulated')
    throw new DeviceError('backend_inference_required', 501, 'Classifications are produced by the server\'s own inference (Phase 5). Devices may only send simulated classifications in development.');
  return ds_classify(['device' => $dev, 'station_id' => (int)$dev['station_id'], 'source' => 'simulated'], (string)($in['session_ref'] ?? ''), $in);
}
/* for server-side code only (the Phase 5 inference pipeline): never wire request input straight into this */
function disposal_classify_backend($stationId, $ref, $label, $confidence, array $candidates = []) {
  return ds_classify(['device' => null, 'station_id' => (int)$stationId, 'source' => 'backend_inference'], $ref, ['label' => $label, 'confidence' => $confidence, 'candidates' => $candidates]);
}
function ds_classify(array $ctx, $ref, array $in) {
  $label = substr(trim((string)($in['label'] ?? '')), 0, 190);
  $conf = is_numeric($in['confidence'] ?? null) ? max(0.0, min(1.0, (float)$in['confidence'])) : -1.0;
  if ($label === '' || $conf < 0) throw new DeviceError('bad_request', 400, 'label and confidence (0 to 1) are required.');
  $cands = is_array($in['candidates'] ?? null) ? array_slice($in['candidates'], 0, 10) : [];
  $dev = $ctx['device']; $devId = $dev ? (int)$dev['id'] : null;
  return ds_run(function ($pdo) use ($ctx, $ref, $label, $conf, $cands, $dev, $devId) {
    $st = ds_lock_station($pdo, $ctx['station_id']);
    ds_sweep($pdo, $st);
    $s = ds_by_ref($pdo, $ref);
    if (!$s) return ds_refuse('unknown_session', 404, 'No such disposal session.');
    if ((int)$s['station_id'] !== (int)$st['id']) { ds_flag($pdo, $s, 'wrong_station_event', ['op' => 'classify', 'from_station' => $st['code']], $devId); return ds_refuse('wrong_station', 403, 'That session belongs to another station.'); }
    if ($ctx['source'] === 'simulated' && !(dev_mode() && (int)$s['is_simulated'] && (int)$st['is_simulated'] && $dev && (int)$dev['is_simulated'])) {
      ds_flag($pdo, $s, 'simulated_source_on_physical', ['op' => 'classify'], $devId);
      return ds_refuse('simulated_not_allowed', 403, 'Simulated classifications are not accepted for this session.');
    }
    if (in_array($s['state'], DS_FINAL, true)) return ds_refuse('session_ended', 409, 'This session has ended (' . $s['state'] . '). Tap the card again.');
    if ($s['state'] !== 'AWAITING_DETECTION') {
      if ($s['label'] !== null && strcasecmp($s['label'], $label) === 0) {
        ds_log($pdo, $s, (int)$st['id'], $devId, 'classification', 'duplicate_ignored', ['label' => $label]);
        return ['code' => 'duplicate_classification', 'duplicate' => true, 'message' => 'Already classified; nothing new was requested.', 'session' => ds_summary($s)];
      }
      if ($s['label'] !== null) { ds_flag($pdo, $s, 'repeated_classification', ['label' => $label, 'accepted' => $s['label']], $devId); return ds_refuse('already_classified', 409, 'This session already has an accepted item (one item per session).'); }
      return ds_refuse('invalid_state', 409, 'The session is not waiting for an item (' . $s['state'] . ').');
    }
    $cat = classification_category($label); $why = null;
    if (!$cat) $why = 'unknown_label';
    elseif ($conf * 100 < (int)(setting_int('classify_min_confidence') ?? 60)) $why = 'low_confidence';
    else foreach ($cands as $c) {
      $cc = is_array($c) ? classification_category($c['label'] ?? '') : null; $cf = is_array($c) && is_numeric($c['confidence'] ?? null) ? (float)$c['confidence'] : 0;
      if ($cc && $cc !== $cat && $cf >= $conf - 0.15) { $why = 'ambiguous'; break; }
    }
    if ($why) {
      $pdo->prepare('UPDATE disposal_sessions SET classify_attempts = classify_attempts + 1 WHERE id = ?')->execute([(int)$s['id']]);
      $att = (int)$s['classify_attempts'] + 1; $max = (int)(setting_int('classify_max_attempts') ?? 3);
      ds_log($pdo, $s, (int)$st['id'], $devId, 'classification', 'rejected_' . $why, ['label' => $label, 'confidence' => $conf, 'source' => $ctx['source'], 'attempt' => $att]);
      $msg = ['unknown_label' => 'Item not recognised.', 'low_confidence' => 'Not sure what this item is.', 'ambiguous' => 'The item could belong to more than one bin.'][$why];
      if ($att >= $max) { ds_move($pdo, $s, 'REJECTED', 'classification_failed', ['attempts' => $att], null, $devId); return ds_refuse($why, 422, $msg . ' Session ended after ' . $att . ' attempts.', ['final' => true, 'session' => ds_summary($s)]); }
      return ds_refuse($why, 422, $msg . ' Show the item again.', ['attempts_left' => $max - $att]);
    }
    $pdo->prepare('UPDATE disposal_sessions SET label = ?, category = ?, confidence = ?, classification_source = ?, classified_at = NOW() WHERE id = ?')->execute([$label, $cat, $conf, $ctx['source'], (int)$s['id']]);
    $s['label'] = $label; $s['category'] = $cat;
    ds_move($pdo, $s, 'ITEM_CLASSIFIED', 'item_classified', ['label' => $label, 'category' => $cat, 'confidence' => $conf, 'source' => $ctx['source']], null, $devId);
    ds_move($pdo, $s, 'CHECKING_AVAILABILITY', 'checking_availability', [], null, $devId);
    [$ok, $basis, $comp] = ds_availability($pdo, $st, $cat);
    if (!$ok) { ds_move($pdo, $s, 'REJECTED', 'compartment_unavailable', ['category' => $cat, 'basis' => $basis], null, $devId); return ds_refuse('compartment_unavailable', 409, CATS[$cat]['name'] . ' compartment is not available. Do not deposit.', ['basis' => $basis, 'final' => true, 'session' => ds_summary($s)]); }
    if ($basis === 'dev_bypass') ds_log($pdo, $s, (int)$st['id'], $devId, 'availability', 'dev_bypass_used', ['category' => $cat, 'warning' => 'availability NOT checked (development bypass)']);
    $s['compartment_id'] = (int)$comp['id'];
    $cmd = ds_queue($pdo, $s, (int)$comp['id'], 'open', ds_secs('open'));
    $pdo->prepare('UPDATE disposal_sessions SET compartment_id = ?, availability_basis = ?, open_command_id = ? WHERE id = ?')->execute([(int)$comp['id'], $basis, $cmd, (int)$s['id']]);
    $s['open_command_id'] = $cmd;
    ds_move($pdo, $s, 'OPEN_REQUESTED', 'open_requested', ['command_id' => $cmd, 'compartment' => $cat, 'availability' => $basis], ds_secs('open'), $devId);
    return ['code' => 'open_requested', 'message' => 'Opening the ' . CATS[$cat]['name'] . ' compartment.', 'command_id' => $cmd, 'session' => ds_summary($s)];
  });
}

/* [available?, basis, compartment row]. Fails closed: unknown, stale, unaccepted source, fault, full, disabled -> not available. */
function ds_availability($pdo, $st, $cat) {
  $c = rows($pdo, 'SELECT *, (availability_at IS NOT NULL AND availability_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)) AS fresh FROM compartments WHERE station_id = ? AND category = ? FOR UPDATE',
    [(int)(setting_int('availability_max_age_seconds') ?? 300), (int)$st['id'], $cat])[0] ?? null;
  if (!$c || $c['status'] !== 'active') return [false, 'compartment_disabled', $c];
  if (val($pdo, "SELECT 1 FROM compartments WHERE station_id = ? AND position = 'open' LIMIT 1", [(int)$st['id']])) return [false, 'a_compartment_is_reported_open', $c];
  if (val($pdo, "SELECT 1 FROM device_commands WHERE station_id = ? AND action IN ('open','close','recover') AND status IN ('queued','delivered') AND expires_at > NOW() LIMIT 1", [(int)$st['id']])) return [false, 'another_command_pending', $c];
  if ((int)$st['is_simulated'] && dev_mode() && (int)$st['dev_availability_bypass']) return [true, 'dev_bypass', $c];
  /* Phase 4: a student's full-bin report does NOT block or unblock a compartment; only the sensor status does */
  if ($c['availability'] !== 'available') return [false, 'availability_' . $c['availability'], $c];
  if (!(int)$c['fresh']) return [false, 'availability_stale', $c];
  $srcOk = (int)$st['is_simulated'] ? $c['availability_source'] === 'simulated' : in_array($c['availability_source'], PHYSICAL_AVAILABILITY_SOURCES, true);
  if (!$srcOk) return [false, 'availability_source_not_accepted', $c];
  return [true, 'reported:' . $c['availability_source'], $c];
}

/* ---------- direct availability report: SIMULATED stations only (scripted tests). Physical stations send ultrasonic distances
   (op "reading", lib/bins.php) and the server computes the status; a physical device cannot assert a status itself. ---------- */
function disposal_availability(array $dev, array $in) {
  ds_need_type($dev, 'bin_controller');
  $src = (string)($in['source'] ?? '');
  $okSrc = (int)$dev['is_simulated'] ? $src === 'simulated' : in_array($src, PHYSICAL_AVAILABILITY_SOURCES, true);
  if (!$okSrc) throw new DeviceError('unknown_source', 422, 'Availability source not accepted for this station.');
  if (!(int)$dev['is_simulated']) throw new DeviceError('use_reading', 422, 'Physical stations send ultrasonic readings (op "reading"); the server computes the availability.');
  $rep = is_array($in['compartments'] ?? null) ? $in['compartments'] : [];
  foreach ($rep as $cat => $v) if (!isset(CATS[$cat]) || !in_array($v, ['available', 'full', 'fault', 'unknown'], true)) throw new DeviceError('bad_request', 400, 'compartments: {"bio"|"non"|"rec": "available"|"full"|"fault"|"unknown"}.');
  if (!$rep) throw new DeviceError('bad_request', 400, 'No compartments reported.');
  return ds_run(function ($pdo) use ($dev, $src, $rep) {
    $st = ds_lock_station($pdo, $dev['station_id']);
    ds_sweep($pdo, $st);
    foreach ($rep as $cat => $v) {
      $pdo->prepare('UPDATE compartments SET availability = ?, availability_source = ?, availability_at = NOW(), fill_pct = NULL, distance_cm = NULL, sensor_error = ? WHERE station_id = ? AND category = ?')->execute([$v, $src, '', (int)$st['id'], $cat]);
      ds_log($pdo, null, (int)$st['id'], (int)$dev['id'], 'availability', $cat . '_' . $v, ['source' => $src]);
    }
    return ['code' => 'availability_recorded', 'message' => 'Recorded.'];
  });
}

/* ---------- command polling ---------- */
function disposal_poll(array $dev) {
  ds_need_type($dev, 'bin_controller');
  return ds_run(function ($pdo) use ($dev) {
    $st = ds_lock_station($pdo, $dev['station_id']);
    $s = ds_sweep($pdo, $st);
    $out = [];
    foreach (rows($pdo, "SELECT c.*, TIMESTAMPDIFF(MICROSECOND, NOW(6), c.expires_at) DIV 1000 AS ms_left, m.category, m.servo_channel, ds.reference
        FROM device_commands c LEFT JOIN compartments m ON m.id = c.compartment_id LEFT JOIN disposal_sessions ds ON ds.id = c.session_id
        WHERE c.station_id = ? AND c.status IN ('queued','delivered') AND c.expires_at > NOW() ORDER BY c.id FOR UPDATE", [(int)$st['id']]) as $c) {
      $pdo->prepare("UPDATE device_commands SET status = 'delivered', delivered_at = COALESCE(delivered_at, NOW()), delivered_to = ?, delivery_count = delivery_count + 1 WHERE id = ?")->execute([(int)$dev['id'], (int)$c['id']]);
      if ($c['delivered_at'] === null) ds_log($pdo, $c['session_id'] ? ['id' => $c['session_id']] : null, (int)$st['id'], (int)$dev['id'], 'command', 'delivered_' . $c['action'], ['command_id' => $c['command_id']]);
      $out[] = ['command_id' => $c['command_id'], 'action' => $c['action'], 'compartment' => $c['category'], 'servo_channel' => $c['servo_channel'],
                'session_ref' => $c['reference'], 'expires_in_ms' => max(0, (int)$c['ms_left']), 'delivery' => (int)$c['delivery_count'] + 1];
    }
    return ['code' => 'commands', 'commands' => $out, 'session' => ds_summary($s)];
  });
}

/* ---------- command acknowledgement (idempotent by command_id) ---------- */
function disposal_ack(array $dev, array $in) {
  ds_need_type($dev, 'bin_controller');
  $cmdId = (string)($in['command_id'] ?? '');
  $res = (string)($in['result'] ?? ''); $pos = (string)($in['position'] ?? 'unknown'); $psrc = substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)($in['position_source'] ?? ''))), 0, 30);
  $detail = substr(preg_replace('/[^\x20-\x7E]/', '', (string)($in['detail'] ?? '')), 0, 200);
  if (!preg_match('/^C[0-9a-f]{20}$/', $cmdId) || !in_array($res, ['done', 'failed'], true) || !in_array($pos, ['open', 'closed', 'unknown'], true))
    throw new DeviceError('bad_request', 400, 'command_id, result (done|failed) and position (open|closed|unknown) are required.');
  return ds_run(function ($pdo) use ($dev, $cmdId, $res, $pos, $psrc, $detail) {
    $st = ds_lock_station($pdo, $dev['station_id']);
    ds_sweep($pdo, $st);
    $c = ds_command($pdo, $cmdId);
    if (!$c) return ds_refuse('unknown_command', 404, 'Unknown command.');
    $s = $c['session_id'] ? (rows($pdo, ds_session_sql('id = ?'), [(int)$c['session_id']])[0] ?? null) : null;
    if ((int)$c['station_id'] !== (int)$st['id']) {
      ds_log($pdo, null, (int)$st['id'], (int)$dev['id'], 'ack', 'wrong_station', ['command_id' => $cmdId]);
      return ds_refuse('wrong_station', 403, 'That command belongs to another station.');
    }
    if ($c['delivered_at'] === null) { ds_log($pdo, $s, (int)$st['id'], (int)$dev['id'], 'ack', 'not_delivered', ['command_id' => $cmdId]); return ds_refuse('not_delivered', 409, 'That command was never delivered (poll first).'); }
    if ($c['ack_result'] !== null) {
      if ($c['ack_result'] === $res && $c['ack_position'] === $pos) return ['code' => 'duplicate_ack', 'duplicate' => true, 'message' => 'Already acknowledged.', 'session' => ds_summary($s)];
      ds_log($pdo, $s, (int)$st['id'], (int)$dev['id'], 'ack', 'conflict', ['command_id' => $cmdId, 'first' => [$c['ack_result'], $c['ack_position']], 'now' => [$res, $pos]]);
      if ($s) { ds_flag($pdo, $s, 'ack_conflict', ['command_id' => $cmdId], (int)$dev['id']); if (!in_array($s['state'], DS_FINAL, true) && $s['state'] !== 'NEEDS_REVIEW') ds_move($pdo, $s, 'NEEDS_REVIEW', 'ack_conflict', [], null, (int)$dev['id']); }
      return ds_refuse('ack_conflict', 409, 'Conflicting acknowledgement recorded. An administrator must check the bin.');
    }
    $trusted = ds_position_trusted($st, $pos, $psrc);
    $pdo->prepare('UPDATE device_commands SET acked_at = NOW(), ack_result = ?, ack_position = ?, ack_position_source = ?, ack_detail = ?' . (in_array($c['status'], ['queued', 'delivered'], true) ? ', status = ?' : '') . ' WHERE id = ?')
        ->execute(array_merge([$res, $pos, $psrc, $detail], in_array($c['status'], ['queued', 'delivered'], true) ? [$res === 'done' ? 'acked' : 'failed'] : [], [(int)$c['id']]));
    if ($trusted) {
      $where = $c['compartment_id'] ? 'id = ' . (int)$c['compartment_id'] : 'station_id = ' . (int)$st['id'];
      $pdo->prepare("UPDATE compartments SET position = ?, position_source = ?, position_at = NOW() WHERE $where")->execute([$pos, $psrc]);
    }
    ds_log($pdo, $s, (int)$st['id'], (int)$dev['id'], 'ack', $c['action'] . '_' . $res, ['command_id' => $cmdId, 'position' => $pos, 'position_source' => $psrc, 'position_evidence' => $trusted ? 1 : 0, 'detail' => $detail]);

    if (!in_array($c['status'], ['queued', 'delivered'], true)) {   /* expired / superseded / cancelled: too late */
      if ($s) {
        ds_flag($pdo, $s, 'late_ack', ['command_id' => $cmdId, 'status' => $c['status'], 'result' => $res], (int)$dev['id']);
        if ($c['action'] === 'open' && $res === 'done' && !in_array($s['state'], DS_FINAL, true) && $s['state'] !== 'NEEDS_REVIEW') ds_move($pdo, $s, 'NEEDS_REVIEW', 'late_open_ack', [], null, (int)$dev['id']);
        if ($c['action'] === 'open' && $res === 'done' && in_array($s['state'], DS_FINAL, true)) ds_station_fault($pdo, $st, 'Compartment opened after its command expired (' . $cmdId . '). Inspect the bin.');
      }
      return ds_refuse('command_expired', 410, 'That command had already expired. Close the compartment locally if it is safe and report the position.', ['close_locally' => true]);
    }
    if (!$s || in_array($s['state'], DS_FINAL, true) || $s['state'] === 'NEEDS_REVIEW') return ['code' => 'ack_recorded', 'message' => 'Recorded.', 'session' => ds_summary($s)];

    if ($c['action'] === 'open' && $s['state'] === 'OPEN_REQUESTED') {
      if ($res === 'done') {
        $pdo->prepare('UPDATE disposal_sessions SET opened_at = NOW() WHERE id = ?')->execute([(int)$s['id']]);
        ds_move($pdo, $s, 'AWAITING_DEPOSIT', 'opened', ['position_evidence' => $trusted ? $pos : 'none (acknowledgement only)'], ds_secs('deposit'), (int)$dev['id']);
        if (in_array('cancel_requested', explode(',', $s['flags']), true)) ds_close($pdo, $s, 'cancelled', (int)$dev['id']);
      } elseif ($trusted && $pos === 'closed') {
        ds_move($pdo, $s, 'FAILED', 'open_failed', ['detail' => $detail], null, (int)$dev['id']);
      } else {
        ds_station_fault($pdo, $st, 'Opening of ' . $s['reference'] . ' failed and the lid position is unknown.');
        ds_move($pdo, $s, 'NEEDS_REVIEW', 'open_failed_position_unknown', ['detail' => $detail], null, (int)$dev['id']);
      }
    } elseif ($c['action'] === 'close' && $s['state'] === 'CLOSE_REQUESTED' && $c['command_id'] === $s['close_command_id']) {
      $pdo->prepare('UPDATE disposal_sessions SET close_result = ?, close_position = ?, close_position_source = ?, closed_at = NOW() WHERE id = ?')->execute([$res, $pos, $psrc, (int)$s['id']]);
      if ($res === 'done' && $trusted && $pos === 'closed') ds_finalize($pdo, $s, (int)$dev['id']);
      else {
        ds_station_fault($pdo, $st, 'Close of ' . $s['reference'] . ($res === 'failed' ? ' failed (possible obstruction)' : ' acknowledged without lid position evidence') . '. Inspect the bin.');
        ds_move($pdo, $s, 'NEEDS_REVIEW', $res === 'failed' ? 'close_failed' : 'close_not_verified', ['detail' => $detail, 'position' => $pos, 'position_source' => $psrc], null, (int)$dev['id']);
      }
    } else ds_log($pdo, $s, (int)$st['id'], (int)$dev['id'], 'ack', 'out_of_order', ['command_id' => $cmdId, 'state' => $s['state']]);
    return ['code' => 'ack_recorded', 'message' => 'Recorded.', 'session' => ds_summary($s)];
  });
}

function ds_close($pdo, array &$s, $reason, $devId = null) {
  $close = ds_queue($pdo, $s, (int)$s['compartment_id'], 'close', ds_secs('close'));
  $pdo->prepare('UPDATE disposal_sessions SET close_command_id = ?, close_reason = ? WHERE id = ?')->execute([$close, $reason, (int)$s['id']]);
  $s['close_command_id'] = $close; $s['close_reason'] = $reason;
  ds_move($pdo, $s, 'CLOSE_REQUESTED', 'close_' . $reason, ['command_id' => $close], ds_secs('close'), $devId);
  return $close;
}

/* ---------- deposit verification ---------- */
function disposal_verify(array $dev, array $in, $eventId) {
  ds_need_type($dev, 'bin_controller');
  $ref = (string)($in['session_ref'] ?? ''); $cat = (string)($in['compartment'] ?? ''); $src = (string)($in['source'] ?? '');
  if ($ref === '' || !isset(CATS[$cat]) || $src === '') throw new DeviceError('bad_request', 400, 'session_ref, compartment (bio|non|rec) and source are required.');
  return ds_run(function ($pdo) use ($dev, $ref, $cat, $src, $eventId) {
    $st = ds_lock_station($pdo, $dev['station_id']);
    ds_sweep($pdo, $st);
    $s = ds_by_ref($pdo, $ref);
    if (!$s) return ds_refuse('unknown_session', 404, 'No such disposal session.');
    $devId = (int)$dev['id'];
    if ((int)$s['station_id'] !== (int)$st['id']) { ds_flag($pdo, $s, 'wrong_station_event', ['op' => 'verify', 'from_station' => $st['code']], $devId); return ds_refuse('wrong_station', 403, 'That session belongs to another station.'); }
    if ($src === 'simulated') {
      if (!(dev_mode() && (int)$dev['is_simulated'] && (int)$s['is_simulated'] && (int)$st['is_simulated'])) {
        ds_flag($pdo, $s, 'simulated_source_on_physical', ['op' => 'verify'], $devId);
        return ds_refuse('simulated_not_allowed', 403, 'Simulated verification can never complete a physical session.');
      }
      $trusted = true;
    } elseif (in_array($src, PHYSICAL_VERIFICATION_SOURCES, true) && !(int)$st['is_simulated']) $trusted = in_array($src, PHYSICAL_VERIFICATION_TRUSTED, true);
    else return ds_refuse('unknown_source', 422, 'Verification source not accepted for this station.');
    if (in_array($s['state'], DS_FINAL, true)) return ds_refuse('session_ended', 409, 'This session has ended (' . $s['state'] . ').');
    if ($s['category'] !== null && $cat !== $s['category']) { ds_flag($pdo, $s, 'verification_wrong_compartment', ['reported' => $cat, 'expected' => $s['category']], $devId); return ds_refuse('wrong_compartment', 422, 'The deposit was reported in a different compartment than the one opened.'); }
    if ((int)$s['deposit_verified']) { ds_flag($pdo, $s, 'extra_deposit_event', ['event_id' => $eventId], $devId); return ['code' => 'already_verified', 'duplicate' => true, 'message' => 'The deposit of this session was already verified (one item per session).', 'session' => ds_summary($s)]; }
    if ($s['state'] !== 'AWAITING_DEPOSIT') { ds_log($pdo, $s, (int)$st['id'], $devId, 'verification', 'out_of_order', ['state' => $s['state'], 'source' => $src]); return ds_refuse('invalid_state', 409, 'The session is not waiting for a deposit (' . $s['state'] . ').'); }
    if (!$trusted) {
      $pdo->prepare('UPDATE disposal_sessions SET verification_source = ? WHERE id = ?')->execute([$src, (int)$s['id']]);
      ds_log($pdo, $s, (int)$st['id'], $devId, 'verification', 'recorded_untrusted', ['source' => $src, 'event_id' => $eventId, 'note' => 'not an accepted proof of disposal yet: no points']);
      return ['http' => 202, 'code' => 'verification_not_trusted', 'message' => 'Recorded as evidence only. This sensor is not an accepted proof of disposal yet.', 'session' => ds_summary($s)];
    }
    $pdo->prepare('UPDATE disposal_sessions SET deposit_verified = 1, verification_source = ?, verification_trusted = 1, verified_at = NOW(), verify_event_id = ? WHERE id = ?')->execute([$src, $eventId, (int)$s['id']]);
    $s['deposit_verified'] = 1; $s['verification_trusted'] = 1;
    ds_log($pdo, $s, (int)$st['id'], $devId, 'verification', 'deposit_verified', ['source' => $src, 'event_id' => $eventId]);
    $close = ds_close($pdo, $s, 'deposited', $devId);
    return ['code' => 'deposit_verified', 'message' => 'Deposit verified. Closing the compartment.', 'command_id' => $close, 'session' => ds_summary($s)];
  });
}

/* ---------- finalisation: the ONLY place a disposal can earn points ---------- */
function ds_finalize($pdo, array &$s, $devId = null, $actorId = null) {
  ds_move($pdo, $s, 'FINALIZING', 'finalizing', [], null, $devId, $actorId);
  if (!((int)$s['deposit_verified'] && (int)$s['verification_trusted'])) {
    $cancel = $s['close_reason'] === 'cancelled';
    ds_move($pdo, $s, $cancel ? 'CANCELLED' : 'EXPIRED', $cancel ? 'cancelled' : ($s['verification_source'] ? 'verification_not_trusted' : 'deposit_not_verified'), ['points' => 0], null, $devId, $actorId);
    if (!$cancel) ds_abandon_check($pdo, $s);
    return;
  }
  $u = lock_user($pdo, $s['user_id']);
  $pts = 0; $lid = null; $dep = null;
  if ($u['status'] !== 'active') ds_flag($pdo, $s, 'account_disabled_before_award', [], $devId);
  elseif (!(int)$u['is_simulated'] && !VERIFIED_DISPOSAL_ENABLED) ds_flag($pdo, $s, 'real_earning_disabled', [], $devId);
  else {
    $pdo->prepare("INSERT INTO deposits (user_id, item, chosen, actual, status, points, session_id) VALUES (?,?,?,?, 'accepted', 0, ?)")->execute([(int)$u['id'], $s['label'], $s['category'], $s['category'], (int)$s['id']]);
    $dep = (int)$pdo->lastInsertId();
    [$lid, $pts] = ledger_earn($pdo, $u, $s['category'], $dep, 'earn:session:' . $s['reference']);
    if ($lid) $pdo->prepare('UPDATE deposits SET points = ?, ledger_id = ? WHERE id = ?')->execute([$pts, $lid, $dep]);
  }
  $pdo->prepare('UPDATE disposal_sessions SET points_awarded = ?, ledger_id = ?, deposit_id = ? WHERE id = ?')->execute([$pts, $lid, $dep, (int)$s['id']]);
  $s['points_awarded'] = $pts;
  ds_move($pdo, $s, 'COMPLETED', 'deposit_completed', ['points' => $pts, 'ledger_id' => $lid, 'deposit_id' => $dep], null, $devId, $actorId);
}

/* ---------- cancel (student pressed cancel on the bin) ---------- */
function disposal_cancel(array $dev, array $in) {
  ds_need_type($dev, 'bin_controller');
  $ref = (string)($in['session_ref'] ?? '');
  return ds_run(function ($pdo) use ($dev, $ref) {
    $st = ds_lock_station($pdo, $dev['station_id']);
    ds_sweep($pdo, $st);
    $s = ds_by_ref($pdo, $ref);
    if (!$s) return ds_refuse('unknown_session', 404, 'No such disposal session.');
    $devId = (int)$dev['id'];
    if ((int)$s['station_id'] !== (int)$st['id']) { ds_flag($pdo, $s, 'wrong_station_event', ['op' => 'cancel'], $devId); return ds_refuse('wrong_station', 403, 'That session belongs to another station.'); }
    if (in_array($s['state'], DS_FINAL, true)) return ds_refuse('session_ended', 409, 'This session has already ended.');
    if ($s['state'] === 'AWAITING_DETECTION') { ds_move($pdo, $s, 'CANCELLED', 'cancelled_by_student', [], null, $devId); return ['code' => 'cancelled', 'message' => 'Cancelled.', 'session' => ds_summary($s)]; }
    if ($s['state'] === 'OPEN_REQUESTED') {
      $c = ds_command($pdo, $s['open_command_id']);
      if ($c && $c['status'] === 'queued') {
        $pdo->prepare("UPDATE device_commands SET status = 'cancelled' WHERE id = ?")->execute([(int)$c['id']]);
        ds_move($pdo, $s, 'CANCELLED', 'cancelled_before_open', [], null, $devId);
        return ['code' => 'cancelled', 'message' => 'Cancelled before the compartment opened.', 'session' => ds_summary($s)];
      }
      ds_flag($pdo, $s, 'cancel_requested', [], $devId);
      return ['http' => 202, 'code' => 'cancel_pending', 'message' => 'The compartment is opening; it will be closed right after.', 'session' => ds_summary($s)];
    }
    if ($s['state'] === 'AWAITING_DEPOSIT') { $close = ds_close($pdo, $s, 'cancelled', $devId); return ['code' => 'closing', 'message' => 'Closing the compartment.', 'command_id' => $close, 'session' => ds_summary($s)]; }
    return ds_refuse('invalid_state', 409, 'The session cannot be cancelled now (' . $s['state'] . ').');
  });
}

/* ---------- heartbeat, device status, restart recovery ---------- */
function disposal_heartbeat(array $dev, array $in) {
  $fw = substr(preg_replace('/[^A-Za-z0-9._+-]/', '', (string)($in['firmware'] ?? '')), 0, 40);
  $boot = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string)($in['boot_id'] ?? '')), 0, 40);
  $faults = is_array($in['faults'] ?? null) ? array_slice(array_map(fn($f) => substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)$f)), 0, 40), $in['faults']), 0, 8) : [];
  $faultTxt = substr(implode(',', array_filter($faults)), 0, 255);
  $pos = is_array($in['compartments'] ?? null) ? $in['compartments'] : [];
  return ds_run(function ($pdo) use ($dev, $fw, $boot, $faultTxt, $pos) {
    $st = ds_lock_station($pdo, $dev['station_id']);
    $d = rows($pdo, 'SELECT * FROM devices WHERE id = ? FOR UPDATE', [(int)$dev['id']])[0];
    $pdo->prepare('UPDATE devices SET last_heartbeat_at = NOW(), firmware_version = ?, boot_id = ?, fault_status = ? WHERE id = ?')->execute([$fw, $boot, $faultTxt, (int)$d['id']]);
    if ($faultTxt !== $d['fault_status']) ds_log($pdo, null, (int)$st['id'], (int)$d['id'], 'fault', $faultTxt === '' ? 'faults_cleared' : 'faults_reported', ['faults' => $faultTxt]);
    $evidence = [];
    if ($dev['device_type'] === 'bin_controller') foreach ($pos as $cat => $p) {
      if (!isset(CATS[$cat]) || !is_array($p)) continue;
      $pp = (string)($p['position'] ?? 'unknown'); $ps = substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)($p['position_source'] ?? ''))), 0, 30);
      if (ds_position_trusted($st, $pp, $ps)) { $pdo->prepare('UPDATE compartments SET position = ?, position_source = ?, position_at = NOW() WHERE station_id = ? AND category = ?')->execute([$pp, $ps, (int)$st['id'], $cat]); $evidence[$cat] = $pp; }
    }
    $restart = $dev['device_type'] === 'bin_controller' && $d['boot_id'] !== '' && $boot !== '' && $boot !== $d['boot_id'];
    if ($restart) ds_on_restart($pdo, $st, $d, $evidence);
    $s = ds_sweep($pdo, $st);
    return ['code' => 'heartbeat_ok', 'restart_detected' => $restart, 'station' => ['code' => $st['code'], 'fault' => $st['fault'] !== ''], 'session' => ds_summary($s)];
  });
}
/* The bin controller rebooted: anything it had in progress is lost. Commands it may not have executed are superseded. The
   active session ends safely if the lid is confirmed closed, and is blocked for review if the lid position is unknown. */
function ds_on_restart($pdo, $st, $d, array $evidence) {
  ds_log($pdo, null, (int)$st['id'], (int)$d['id'], 'device', 'restart_detected', ['previous_boot' => $d['boot_id'], 'position_evidence' => $evidence]);
  $pdo->prepare("UPDATE device_commands SET status = 'superseded' WHERE station_id = ? AND status IN ('queued','delivered')")->execute([(int)$st['id']]);
  $s = ds_active($pdo, $st['id']);
  if (!$s || $s['state'] === 'NEEDS_REVIEW') return;
  $cat = $s['category']; $closed = $cat && ($evidence[$cat] ?? null) === 'closed';
  if ($s['state'] === 'AWAITING_DETECTION') { ds_move($pdo, $s, 'FAILED', 'device_restart', ['note' => 'nothing had been opened'], null, (int)$d['id']); return; }
  if ($s['state'] === 'OPEN_REQUESTED') {
    $c = ds_command($pdo, $s['open_command_id']);
    if (!$c || $c['delivered_at'] === null) { ds_move($pdo, $s, 'FAILED', 'device_restart', ['note' => 'open command never delivered'], null, (int)$d['id']); return; }
  }
  if (!$closed) { ds_station_fault($pdo, $st, 'Bin restarted during ' . $s['reference'] . ' with unknown lid position.'); ds_move($pdo, $s, 'NEEDS_REVIEW', 'device_restart_position_unknown', [], null, (int)$d['id']); return; }
  if ($s['state'] === 'CLOSE_REQUESTED') { $pdo->prepare("UPDATE disposal_sessions SET close_result = 'restart', close_position = 'closed', closed_at = NOW() WHERE id = ?")->execute([(int)$s['id']]); ds_finalize($pdo, $s, (int)$d['id']); return; }
  ds_move($pdo, $s, 'FAILED', 'device_restart', ['note' => 'lid confirmed closed after restart'], null, (int)$d['id']);
}

/* ---------- administrator review of NEEDS_REVIEW ---------- */
function disposal_review($adminId, $ref, $outcome, $note, $confirmClosed) {
  $note = trim((string)$note);
  if (!in_array($outcome, ['no_award', 'award'], true)) throw new LedgerError('Choose an outcome.');
  if (!$confirmClosed) throw new LedgerError('Inspect the bin first and confirm that every compartment is physically closed.');
  if (strlen($note) < 5) throw new LedgerError('Write what you found (at least 5 characters).');
  $sid = val($GLOBALS['pdo'], 'SELECT station_id FROM disposal_sessions WHERE reference = ?', [(string)$ref]);
  if (!$sid) throw new LedgerError('Session not found.');
  return tx(function ($pdo) use ($adminId, $ref, $outcome, $note, $sid) {
    $st = ds_lock_station($pdo, $sid);
    $s = ds_by_ref($pdo, $ref);
    if ($s['state'] !== 'NEEDS_REVIEW') throw new LedgerError('Session ' . $ref . ' is not waiting for review (' . $s['state'] . ').');
    if ((int)$s['is_simulated'] && !dev_mode()) throw new LedgerError('Simulated sessions can only be handled in development mode.');
    if ($outcome === 'award' && !((int)$s['deposit_verified'] && (int)$s['verification_trusted'])) throw new LedgerError('No trusted deposit verification exists for this session, so it cannot earn points.');
    $pdo->prepare("UPDATE device_commands SET status = 'cancelled' WHERE session_id = ? AND status IN ('queued','delivered')")->execute([(int)$s['id']]);
    $pdo->prepare("UPDATE compartments SET position = 'closed', position_source = 'admin_inspection', position_at = NOW() WHERE station_id = ?")->execute([(int)$st['id']]);
    $pdo->prepare("UPDATE stations SET fault = '', fault_at = NULL WHERE id = ?")->execute([(int)$st['id']]);
    $pdo->prepare('UPDATE disposal_sessions SET reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ?')->execute([(int)$adminId, substr($note, 0, 255), (int)$s['id']]);
    ds_log($pdo, $s, (int)$st['id'], null, 'review', $outcome, ['note' => $note, 'compartments_confirmed_closed' => 1], null, null, (int)$adminId);
    if ($outcome === 'award') { $s['close_reason'] = 'deposited'; ds_finalize($pdo, $s, null, (int)$adminId); }
    else ds_move($pdo, $s, 'FAILED', 'review_no_award', ['note' => $note], null, null, (int)$adminId);
    audit_tx('disposal_reviewed', 'session', $ref, ['outcome' => $outcome, 'state' => $s['state'], 'points' => (int)$s['points_awarded'], 'note' => $note]);
    return $s;
  });
}
/* clear a station fault that has no session waiting for review (after inspection) */
function station_clear_fault($code, $note) {
  $note = trim((string)$note);
  if (strlen($note) < 5) throw new LedgerError('Write what you found (at least 5 characters).');
  return tx(function ($pdo) use ($code, $note) {
    $st = rows($pdo, 'SELECT * FROM stations WHERE code = ? FOR UPDATE', [(string)$code])[0] ?? null;
    if (!$st) throw new LedgerError('Unknown station.');
    if ((int)$st['is_simulated'] && !dev_mode()) throw new LedgerError('Simulated stations can only be changed in development mode.');
    if ($st['fault'] === '') return false;
    if (val($pdo, "SELECT 1 FROM disposal_sessions WHERE active_station = ? AND state = 'NEEDS_REVIEW'", [(int)$st['id']])) throw new LedgerError('Resolve the session waiting for review first.');
    $pdo->prepare("UPDATE stations SET fault = '', fault_at = NULL WHERE id = ?")->execute([(int)$st['id']]);
    $pdo->prepare("UPDATE compartments SET position = 'closed', position_source = 'admin_inspection', position_at = NOW() WHERE station_id = ?")->execute([(int)$st['id']]);
    ds_log($pdo, null, (int)$st['id'], null, 'review', 'fault_cleared', ['fault' => $st['fault'], 'note' => $note], null, null, (int)($_SESSION['uid'] ?? 0) ?: null);
    audit_tx('station_fault_cleared', 'station', $code, ['fault' => $st['fault'], 'note' => $note]);
    return true;
  });
}
/* administrator: ask the bin to close every compartment safely (it decides whether that is safe; obstruction = refuse) */
function station_recover($code) {
  return tx(function ($pdo) use ($code) {
    $st = rows($pdo, 'SELECT * FROM stations WHERE code = ? FOR UPDATE', [(string)$code])[0] ?? null;
    if (!$st) throw new LedgerError('Unknown station.');
    if ((int)$st['is_simulated'] && !dev_mode()) throw new LedgerError('Simulated stations can only be changed in development mode.');
    if (val($pdo, "SELECT 1 FROM device_commands WHERE station_id = ? AND action = 'recover' AND status IN ('queued','delivered') AND expires_at > NOW()", [(int)$st['id']])) throw new LedgerError('A recovery command is already pending.');
    $id = 'C' . bin2hex(random_bytes(10));
    $pdo->prepare("INSERT INTO device_commands (command_id, station_id, action, expires_at) VALUES (?,?, 'recover', DATE_ADD(NOW(), INTERVAL 60 SECOND))")->execute([$id, (int)$st['id']]);
    ds_log($pdo, null, (int)$st['id'], null, 'command', 'queued_recover', ['command_id' => $id], null, null, (int)($_SESSION['uid'] ?? 0) ?: null);
    audit_tx('station_recover_requested', 'station', $code, ['command_id' => $id]);
    return $id;
  });
}

/* ---------- scheduler ---------- */
function disposal_housekeeping() {
  global $pdo; $n = 0;
  foreach (rows($pdo, "SELECT DISTINCT station_id FROM disposal_sessions WHERE active_station IS NOT NULL AND deadline_at IS NOT NULL AND deadline_at <= NOW()
                       UNION SELECT DISTINCT station_id FROM device_commands WHERE status IN ('queued','delivered') AND expires_at <= NOW()") as $r) {
    tx(function ($pdo) use ($r) { ds_sweep($pdo, ds_lock_station($pdo, $r['station_id'])); }); $n++;
  }
  $pdo->prepare('DELETE FROM device_nonces WHERE created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)')->execute([DEVICE_NONCE_KEEP]);
  $pdo->exec('DELETE FROM device_events WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)');
  return $n ? "$n station(s) checked for timeouts" : '';
}

/* ---------- one device operation (device_api.php and the development simulator use the SAME function) ----------
   event_id makes retries idempotent: the first answer is stored and returned again for the same event_id and body. */
const DEVICE_OPS = [
  'heartbeat'    => ['types' => ['bin_controller', 'camera_kiosk'], 'event' => false],
  'tap'          => ['types' => ['bin_controller'], 'event' => true],
  'poll'         => ['types' => ['bin_controller'], 'event' => false],
  'ack'          => ['types' => ['bin_controller'], 'event' => false],   /* idempotent by command_id */
  'verify'       => ['types' => ['bin_controller'], 'event' => true],
  'cancel'       => ['types' => ['bin_controller'], 'event' => true],
  'availability' => ['types' => ['bin_controller'], 'event' => true],
  'reading'      => ['types' => ['bin_controller'], 'event' => true],   /* Phase 4: ultrasonic distances */
  'classify'     => ['types' => ['camera_kiosk'], 'event' => true],
];
function device_dispatch(array $dev, array $in) {
  global $pdo;
  $op = (string)($in['op'] ?? '');
  $spec = DEVICE_OPS[$op] ?? null;
  if (!$spec) throw new DeviceError('unknown_op', 400, 'Unknown op.');
  if (!in_array($dev['device_type'], $spec['types'], true)) throw new DeviceError('wrong_device_type', 403, 'This operation is not allowed for a ' . $dev['device_type'] . '.');
  $eid = null; $claim = null;
  if ($spec['event']) {
    $eid = (string)($in['event_id'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_.:-]{8,64}$/', $eid)) throw new DeviceError('bad_request', 400, 'event_id (8 to 64 characters, unique per event) is required for ' . $op . '.');
    $hash = hash('sha256', json_encode($in));
    try { $pdo->prepare('INSERT INTO device_events (device_id, event_id, op, request_hash) VALUES (?,?,?,?)')->execute([(int)$dev['id'], $eid, $op, $hash]); $claim = (int)$pdo->lastInsertId(); }
    catch (PDOException $e) {
      if (!is_duplicate($e)) throw $e;
      $row = rows($pdo, 'SELECT * FROM device_events WHERE device_id = ? AND event_id = ?', [(int)$dev['id'], $eid])[0];
      if (!hash_equals($row['request_hash'], $hash)) throw new DeviceError('event_id_reused', 409, 'This event_id was already used for a different request.');
      if ($row['response'] === null) throw new DeviceError('in_progress', 409, 'This event is still being processed. Retry in a moment.');
      return ['http' => (int)$row['http_status'], 'body' => json_decode($row['response'], true) + ['duplicate' => true, 'replayed_event' => true]];
    }
  }
  try {
    switch ($op) {
      case 'heartbeat': $r = disposal_heartbeat($dev, $in); break;
      case 'tap': $r = disposal_tap($dev, $in['uid'] ?? ''); break;
      case 'poll': $r = disposal_poll($dev); break;
      case 'ack': $r = disposal_ack($dev, $in); break;
      case 'verify': $r = disposal_verify($dev, $in, $eid); break;
      case 'cancel': $r = disposal_cancel($dev, $in); break;
      case 'availability': $r = disposal_availability($dev, $in); break;
      case 'reading': $r = disposal_reading($dev, $in); break;
      case 'classify': $r = disposal_classify($dev, $in); break;
    }
    $http = (int)($r['http'] ?? 200); unset($r['http']);
    $out = ['http' => $http, 'body' => ['ok' => true] + $r];
  } catch (DeviceError $e) {
    $out = ['http' => $e->http, 'body' => ['ok' => false, 'code' => $e->codeName, 'message' => $e->getMessage()] + $e->extra];
  } catch (Throwable $e) {
    if ($claim) { try { $pdo->prepare('DELETE FROM device_events WHERE id = ?')->execute([$claim]); } catch (Throwable $x) {} }   /* unexpected: let a retry run again */
    throw $e;
  }
  if ($claim) $pdo->prepare('UPDATE device_events SET http_status = ?, response = ? WHERE id = ?')->execute([$out['http'], json_encode($out['body']), $claim]);
  return $out;
}
