<?php
/* Phase 4: ultrasonic fill levels per compartment, and full-bin reports reviewed by an administrator. Included by config.php.

   SENSOR RULES
   * The ESP32 sends raw ultrasonic DISTANCES (device_api.php op "reading", signed like every device request). The server turns
     them into a fill level with the compartment's calibration (empty / full distance, measured on the real bin and entered by
     an administrator; nothing is assumed). An uncalibrated compartment reports "Sensor error".
   * Stabilisation: the firmware may send up to 10 samples per compartment; the server ignores invalid echoes and uses the
     MEDIAN of the valid ones. If half or more of the samples are invalid the reading is a Sensor error. A Full compartment
     only becomes Available again when the fill level drops BELOW fill_release_percent (hysteresis), so a bin hovering at the
     threshold does not flicker between Full and Available.
   * Four statuses: Available, Full, Sensor error, Offline (no reading within availability_max_age_seconds, or never).
     Only Available opens (lib/disposal.php ds_availability(), fail closed).

   REPORT RULES
   * A student report never changes the sensor status and never blocks or unblocks a compartment. It records the student,
     the compartment and the sensor reading at that moment. One pending report per student and compartment (UNIQUE key).
   * Only an administrator decides: confirm (valid), dismiss (incorrect / unverified / sensor fault: never a deduction),
     resolve (bin emptied), or confirm a DELIBERATE false report. The last one needs a confirmation, a physical check, written
     evidence and a reason, is refused when the sensor gave no valid "not full" reading at report time, and books the Phase 2
     false-report penalty (capped at the balance, once per report) in the same transaction as the decision and its audit row. */

const BIN_STATUS = ['available' => ['Available', 'ok'], 'full' => ['Full', 'bad'], 'fault' => ['Sensor error', 'bad'], 'offline' => ['Offline', 'warn']];
const SENSOR_MAX_SAMPLES = 10;
const SENSOR_RANGE_MARGIN = 0.25;   /* a distance beyond the calibrated empty depth + 25 % is treated as an invalid echo */
const READINGS_KEEP_DAYS = 14;
const SIM_CALIBRATION = [100.0, 10.0];   /* SIMULATED stations only: empty / full distance in cm (not a real bin) */
const REPORT_STATES = ['open' => ['Pending review', 'warn'], 'confirmed' => ['Confirmed full', 'ok'], 'dismissed' => ['Dismissed, no deduction', ''],
  'emptied' => ['Resolved: bin emptied', 'ok'], 'false_report' => ['Confirmed false report', 'bad'], 'cancelled' => ['Cancelled', '']];
const DISMISS_REASONS = ['not_full' => 'Checked: not full (honest mistake, no deduction)', 'sensor_fault' => 'Sensor fault or no usable reading',
  'insufficient_evidence' => 'Not enough evidence either way', 'already_handled' => 'Already reported or handled'];

/* ---------- status of one compartment row (needs the computed column "fresh") ---------- */
function comp_status(array $c) {
  if (($c['status'] ?? 'active') !== 'active' || empty($c['availability_at']) || !(int)($c['fresh'] ?? 0)) return 'offline';
  return ['available' => 'available', 'full' => 'full', 'fault' => 'fault'][$c['availability']] ?? 'offline';
}
function comp_pill($status) { return pill(...BIN_STATUS[$status] ?? [$status, '']); }
function report_pill($s) { return pill(...REPORT_STATES[$s] ?? [$s, '']); }
function fresh_sql($alias = 'm') { return "($alias.availability_at IS NOT NULL AND $alias.availability_at >= DATE_SUB(NOW(), INTERVAL " . (int)(setting_int('availability_max_age_seconds') ?? 300) . " SECOND))"; }

/* compartments of the stations shown on dashboards: production = physical stations only; development = all (labelled).
   $sim = 0/1 restricts to physical / simulated stations. Grouped by station. */
function bin_overview($pdo, $sim = null) {
  $w = "s.status = 'active'" . (dev_mode() ? '' : ' AND s.is_simulated = 0') . ($sim === null ? '' : ' AND s.is_simulated = ' . ((int)$sim ? 1 : 0));
  $out = [];
  foreach (rows($pdo, 'SELECT m.*, ' . fresh_sql() . ' fresh, TIMESTAMPDIFF(SECOND, m.availability_at, NOW()) age, s.code station_code, s.name station_name, s.is_simulated station_sim,
      (SELECT COUNT(*) FROM alerts a WHERE a.station_id = s.id AND a.bin = m.category AND a.status IN (\'open\',\'confirmed\')) reports
      FROM compartments m JOIN stations s ON s.id = m.station_id WHERE ' . $w . ' ORDER BY s.is_simulated, s.code, m.id') as $c) {
    $c['state'] = comp_status($c);
    $out[$c['station_id']]['code'] = $c['station_code']; $out[$c['station_id']]['name'] = $c['station_name']; $out[$c['station_id']]['sim'] = (int)$c['station_sim'];
    $out[$c['station_id']]['comps'][$c['category']] = $c;
  }
  return $out;
}
function ago($secs) { $s = max(0, (int)$secs); return $s < 90 ? $s . ' s ago' : ($s < 5400 ? round($s / 60) . ' min ago' : round($s / 3600) . ' h ago'); }
/* one line of text about the latest reading */
function reading_text(array $c) {
  if (empty($c['availability_at'])) return 'No reading yet';
  $t = 'last reading ' . ago($c['age']);
  if ($c['availability'] === 'fault') return 'Sensor error (' . ($c['sensor_error'] ?: 'unknown') . '), ' . $t;
  return ($c['fill_pct'] !== null ? (int)$c['fill_pct'] . '% full, ' : '') . $t;
}

/* ---------- one compartment reading -> [status, fill %, median distance, error, samples, valid samples] ---------- */
function sensor_fill(array $c, $raw) {
  if (!is_array($raw)) return ['fault', null, null, 'bad_format', 0, 0];
  if (isset($raw['error'])) return ['fault', null, null, 'sensor:' . substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)$raw['error'])), 0, 30), 0, 0];
  $s = $raw['distance_cm'] ?? null;
  $s = is_array($s) ? array_slice(array_values($s), 0, SENSOR_MAX_SAMPLES) : ($s === null ? [] : [$s]);
  if (!$s) return ['fault', null, null, 'no_distance', 0, 0];
  $empty = $c['empty_distance_cm'] !== null ? (float)$c['empty_distance_cm'] : null; $full = $c['full_distance_cm'] !== null ? (float)$c['full_distance_cm'] : null;
  if ($empty === null || $full === null || $empty - $full < 1) return ['fault', null, null, 'not_calibrated', count($s), 0];
  $ok = array_values(array_filter($s, fn($d) => is_int($d) || is_float($d) ? ($d > 0 && $d <= $empty * (1 + SENSOR_RANGE_MARGIN)) : false));
  if (count($ok) * 2 <= count($s)) return ['fault', null, null, $ok ? 'unstable_readings' : 'out_of_range', count($s), count($ok)];
  sort($ok); $n = count($ok);
  $d = $n % 2 ? $ok[intdiv($n, 2)] : ($ok[$n / 2 - 1] + $ok[$n / 2]) / 2;
  $fill = (int)max(0, min(100, round(($empty - $d) / ($empty - $full) * 100)));
  $fullAt = (int)(setting_int('fill_full_percent') ?? 90); $release = (int)(setting_int('fill_release_percent') ?? 80);
  $isFull = $fill >= $fullAt || ($c['availability'] === 'full' && $fill >= $release);
  return [$isFull ? 'full' : 'available', $fill, round($d, 1), '', count($s), $n];
}

/* ---------- device op "reading" (ESP32 bin controller) ----------
   {"op":"reading","event_id":"..","source":"ultrasonic","compartments":{"bio":{"distance_cm":[41.2,40.9,41.0]},"non":{"error":"timeout"},"rec":{"distance_cm":12.5}}} */
function disposal_reading(array $dev, array $in) {
  ds_need_type($dev, 'bin_controller');
  $src = (string)($in['source'] ?? '');
  $okSrc = (int)$dev['is_simulated'] ? $src === 'simulated' : in_array($src, PHYSICAL_AVAILABILITY_SOURCES, true);
  if (!$okSrc) throw new DeviceError('unknown_source', 422, 'Reading source not accepted for this station (' . ((int)$dev['is_simulated'] ? 'simulated' : implode('/', PHYSICAL_AVAILABILITY_SOURCES)) . ').');
  $rep = is_array($in['compartments'] ?? null) ? $in['compartments'] : [];
  if (!$rep) throw new DeviceError('bad_request', 400, 'No compartments reported.');
  foreach ($rep as $cat => $v) if (!isset(CATS[$cat])) throw new DeviceError('bad_request', 400, 'compartments: {"bio"|"non"|"rec": {"distance_cm": number or [numbers]} or {"error": "code"}}.');
  return ds_run(function ($pdo) use ($dev, $src, $rep) {
    $st = ds_lock_station($pdo, $dev['station_id']);
    ds_sweep($pdo, $st);
    $res = [];
    foreach ($rep as $cat => $raw) {
      $c = rows($pdo, 'SELECT * FROM compartments WHERE station_id = ? AND category = ? FOR UPDATE', [(int)$st['id'], $cat])[0] ?? null;
      if (!$c) continue;
      [$status, $fill, $dist, $err, $n, $nv] = sensor_fill($c, $raw);
      $pdo->prepare('UPDATE compartments SET availability = ?, availability_source = ?, availability_at = NOW(), fill_pct = ?, distance_cm = ?, sensor_error = ? WHERE id = ?')
          ->execute([$status, $src, $fill, $dist, $err, (int)$c['id']]);
      $pdo->prepare('INSERT INTO bin_readings (station_id, compartment_id, device_id, source, samples, valid_samples, distance_cm, fill_pct, status, error) VALUES (?,?,?,?,?,?,?,?,?,?)')
          ->execute([(int)$st['id'], (int)$c['id'], (int)$dev['id'], $src, $n, $nv, $dist, $fill, $status, $err]);
      if ($status !== $c['availability'] || $err !== $c['sensor_error'])   /* the evidence trail records changes, not every reading */
        ds_log($pdo, null, (int)$st['id'], (int)$dev['id'], 'availability', $cat . '_' . $status, ['source' => $src, 'fill_pct' => $fill, 'distance_cm' => $dist, 'error' => $err, 'was' => $c['availability']]);
      $res[$cat] = ['status' => $status, 'fill_pct' => $fill] + ($err !== '' ? ['error' => $err] : []);
    }
    return ['code' => 'reading_recorded', 'message' => 'Recorded.', 'compartments' => $res];
  });
}

/* ---------- calibration (administrator, after measuring the real bin) ---------- */
function bin_calibrate($code, $cat, $empty, $full) {
  if (!isset(CATS[$cat])) throw new LedgerError('Unknown compartment.');
  foreach (['empty' => $empty, 'full' => $full] as $k => $v) if (!is_numeric($v)) throw new LedgerError('Enter both distances in centimetres.');
  $empty = round((float)$empty, 1); $full = round((float)$full, 1);
  if ($empty < 5 || $empty > 500) throw new LedgerError('Empty distance: 5 to 500 cm (sensor to the bottom of the empty compartment).');
  if ($full < 0 || $full > $empty - 5) throw new LedgerError('Full distance: from 0 cm up to 5 cm less than the empty distance.');
  return tx(function ($pdo) use ($code, $cat, $empty, $full) {
    $st = rows($pdo, 'SELECT * FROM stations WHERE code = ? FOR UPDATE', [(string)$code])[0] ?? null;
    if (!$st || ((int)$st['is_simulated'] && !dev_mode())) throw new LedgerError('Station not found.');
    $c = rows($pdo, 'SELECT * FROM compartments WHERE station_id = ? AND category = ? FOR UPDATE', [(int)$st['id'], $cat])[0];
    /* the old reading was computed with the old calibration: the compartment waits for a new reading (Offline, fails closed) */
    $pdo->prepare("UPDATE compartments SET empty_distance_cm = ?, full_distance_cm = ?, availability = 'unknown', availability_at = NULL, fill_pct = NULL, distance_cm = NULL, sensor_error = '' WHERE id = ?")
        ->execute([$empty, $full, (int)$c['id']]);
    ds_log($pdo, null, (int)$st['id'], null, 'availability', $cat . '_calibrated', ['empty_cm' => $empty, 'full_cm' => $full, 'was' => [$c['empty_distance_cm'], $c['full_distance_cm']]], null, null, (int)($_SESSION['uid'] ?? 0) ?: null);
    audit_tx('compartment_calibrated', 'station', $st['code'] . ':' . $cat, ['empty_cm' => $empty, 'full_cm' => $full, 'was' => [$c['empty_distance_cm'], $c['full_distance_cm']]]);
    return true;
  });
}

/* ---------- full-bin reports ---------- */
function report_ref() { $c = 'FR-'; for ($i = 0; $i < 8; $i++) $c .= CODE_ALPHABET[random_int(0, strlen(CODE_ALPHABET) - 1)]; return $c; }
/* stations a student can report: real students -> physical stations, simulated students -> simulated stations */
function report_stations($pdo, array $user) {
  return rows($pdo, "SELECT id, code, name FROM stations WHERE status = 'active' AND is_simulated = ? ORDER BY code", [(int)$user['is_simulated'] ? 1 : 0]);
}
function report_submit($uid, $stationId, $bin) {
  global $pdo;
  if (!isset(CATS[$bin])) throw new LedgerError('Choose the compartment that is full.');
  $u = rows($pdo, 'SELECT * FROM users WHERE id = ?', [(int)$uid])[0] ?? null;
  if (!$u || $u['status'] !== 'active' || $u['role'] !== 'student') throw new LedgerError('Only active student accounts can report a bin.');
  $allowed = array_column(report_stations($pdo, $u), null, 'id');
  $stationId = (int)$stationId;
  if ($allowed && !isset($allowed[$stationId])) throw new LedgerError('Choose a bin station.');
  if (!$allowed) $stationId = 0;   /* no station registered yet: the report is still recorded, without a reading */
  try {
    return tx(function ($pdo) use ($u, $stationId, $bin) {
      $c = $stationId ? (rows($pdo, 'SELECT m.*, ' . fresh_sql() . ' fresh FROM compartments m WHERE m.station_id = ? AND m.category = ?', [$stationId, $bin])[0] ?? null) : null;
      $state = $c ? comp_status($c) : null;
      $ref = report_ref();
      $pdo->prepare('INSERT INTO alerts (user_id, user_name, bin, status, reference, station_id, is_simulated, pending_key, sensor_status, sensor_fill_pct, sensor_reading_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
          ->execute([(int)$u['id'], $u['full_name'], $bin, 'open', $ref, $stationId ?: null, (int)$u['is_simulated'], (int)$u['id'] . ':' . $stationId . ':' . $bin,
                     $state, $c && $state !== 'offline' ? $c['fill_pct'] : null, $c ? $c['availability_at'] : null]);
      return ['reference' => $ref, 'sensor' => $state, 'fill' => $c ? $c['fill_pct'] : null];
    });
  } catch (PDOException $e) {
    if (is_duplicate($e, 'alerts_pending')) throw new LedgerError('You already have a pending report for the ' . CATS[$bin]['name'] . ' compartment. The administrator will review it.');
    throw $e;
  }
}
function report_cancel($uid, $id) {
  $n = tx(function ($pdo) use ($uid, $id) {
    $u = $pdo->prepare("UPDATE alerts SET status = 'cancelled', cancelled_at = NOW(), pending_key = NULL WHERE id = ? AND user_id = ? AND status = 'open'");
    $u->execute([(int)$id, (int)$uid]);
    return $u->rowCount();
  });
  if (!$n) throw new LedgerError('That report was already reviewed or does not exist.');
}

/* administrator decision. $act: confirm | dismiss | resolve | false_report. $in: note, reason_code, evidence, confirmed, checked */
const REPORT_MOVES = ['confirm' => [['open'], 'confirmed'], 'dismiss' => [['open', 'confirmed'], 'dismissed'], 'resolve' => [['open', 'confirmed'], 'emptied'], 'false_report' => [['open', 'dismissed'], 'false_report']];
function report_review($adminId, $id, $act, array $in) {
  if (!isset(REPORT_MOVES[$act])) throw new LedgerError('Unknown decision.');
  [$from, $to] = REPORT_MOVES[$act];
  $note = trim((string)($in['note'] ?? '')); $code = (string)($in['reason_code'] ?? ''); $evidence = trim((string)($in['evidence'] ?? ''));
  if ($act === 'dismiss' && !isset(DISMISS_REASONS[$code])) throw new LedgerError('Choose why the report is dismissed.');
  $amount = null;
  if ($act === 'false_report') {
    if (empty($in['confirmed'])) throw new LedgerError('Tick the box to confirm the false report was deliberate. An honest mistake is dismissed, without a deduction.');
    if (empty($in['checked'])) throw new LedgerError('Tick the box to confirm the bin was checked in person. Conflicting sensor readings alone are never enough for a penalty.');
    if (strlen($evidence) < 10) throw new LedgerError('Describe the supporting evidence (at least 10 characters), for example what you saw at the bin and when.');
    if (strlen($note) < 5) throw new LedgerError('Give a documented reason of at least 5 characters.');
    $amount = penalty_amount('false_report');
    if ($amount === null) throw new LedgerError('The false-report penalty amount is not configured. Set it under Points and penalties > Points settings first.');
  }
  try {
    return tx(function ($pdo) use ($adminId, $id, $act, $from, $to, $note, $code, $evidence, $amount) {
      $r = rows($pdo, 'SELECT * FROM alerts WHERE id = ? FOR UPDATE', [(int)$id])[0] ?? null;
      if (!$r || ((int)$r['is_simulated'] && !dev_mode())) throw new LedgerError('Report not found.');
      if (!in_array($r['status'], $from, true)) throw new LedgerError('Report ' . $r['reference'] . ' is ' . (REPORT_STATES[$r['status']][0] ?? $r['status']) . '; that decision is not possible any more.');
      $pen = null;
      if ($act === 'false_report') {
        if ((int)$r['user_id'] === (int)$adminId) throw new LedgerError('You cannot decide on your own report.');
        if ($r['sensor_status'] !== 'available') throw new LedgerError('No penalty: when ' . $r['reference'] . ' was sent the sensor showed ' . ($r['sensor_status'] ? (BIN_STATUS[$r['sensor_status']][0] ?? $r['sensor_status']) : 'no reading')
          . ', so a sensor fault or a really full bin cannot be ruled out. Dismiss the report instead.');
        $pen = ledger_penalty_in($pdo, (int)$r['user_id'], 'false_report', $r['reference'], $note, $amount, ['report' => $r['reference'], 'evidence' => $evidence, 'sensor_fill_pct' => $r['sensor_fill_pct']]);
      }
      $text = $act === 'dismiss' ? DISMISS_REASONS[$code] . ($note !== '' ? ': ' . $note : '') : $note;
      $pdo->prepare('UPDATE alerts SET status = ?, pending_key = NULL, reviewed_by = ?, reviewed_at = NOW(), review_note = ?, evidence = IF(? = \'\', evidence, ?), penalty_ledger_id = COALESCE(?, penalty_ledger_id)'
                  . ($to === 'emptied' ? ', emptied_at = NOW()' : '') . ' WHERE id = ?')
          ->execute([$to, (int)$adminId, substr($text, 0, 255), $evidence, substr($evidence, 0, 500), $pen['ledger_id'] ?? null, (int)$r['id']]);
      audit_tx('report_' . $to, 'report', $r['reference'], ['user_id' => (int)$r['user_id'], 'bin' => $r['bin'], 'station_id' => $r['station_id'], 'from' => $r['status'],
        'sensor_at_report' => [$r['sensor_status'], $r['sensor_fill_pct']], 'note' => $text] + ($pen ? ['penalty' => $pen['actual'], 'requested' => $pen['requested'], 'evidence' => $evidence] : []));
      return ['reference' => $r['reference'], 'to' => $to, 'penalty' => $pen];
    });
  } catch (PDOException $e) {
    if (is_duplicate($e)) throw new LedgerError('A penalty was already recorded for this report. Nothing was changed.');
    throw $e;
  }
}

/* "Done emptying": open and confirmed reports of that compartment are resolved. The sensor status is NOT changed here: the
   compartment opens again only when a valid reading shows it below the release level. $code '' = every station. */
function bin_emptied($bin, $code = '') {
  if (!isset(CATS[$bin])) throw new LedgerError('Unknown bin.');
  return tx(function ($pdo) use ($bin, $code) {
    $st = $code !== '' ? (rows($pdo, 'SELECT * FROM stations WHERE code = ?', [(string)$code])[0] ?? null) : null;
    if ($code !== '' && (!$st || ((int)$st['is_simulated'] && !dev_mode()))) throw new LedgerError('Station not found.');
    $u = $pdo->prepare("UPDATE alerts SET status = 'emptied', emptied_at = NOW(), pending_key = NULL, reviewed_by = ?, reviewed_at = NOW(), review_note = 'bin emptied'
                        WHERE bin = ? AND status IN ('open','confirmed')" . ($st ? ' AND (station_id = ? OR station_id IS NULL)' : '') . (dev_mode() ? '' : ' AND is_simulated = 0'));
    $u->execute(array_merge([(int)($_SESSION['uid'] ?? 0) ?: null, $bin], $st ? [(int)$st['id']] : []));
    if ($st) ds_log($pdo, null, (int)$st['id'], null, 'availability', $bin . '_emptied_by_admin', ['reports_resolved' => $u->rowCount()], null, null, (int)($_SESSION['uid'] ?? 0) ?: null);
    audit_tx('bin_emptied', 'bin', ($st ? $st['code'] . ':' : '') . $bin, ['reports_resolved' => $u->rowCount()]);
    return $u->rowCount();
  });
}

function bin_readings_prune() {
  global $pdo;
  $n = $pdo->exec('DELETE FROM bin_readings WHERE created_at < DATE_SUB(NOW(), INTERVAL ' . READINGS_KEEP_DAYS . ' DAY) LIMIT 5000');
  return $n ? "$n old reading(s) removed" : '';
}
