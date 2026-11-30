<?php
/* Phase 2: points ledger, settings, penalties, administrator adjustments, reversals, account deactivation, reconciliation.
   Included by config.php.

   RULES
   * users.points is a CACHE of SUM(points_ledger.delta) for that user: the AVAILABLE balance. It changes in exactly one place,
     ledger_post(), inside a transaction that holds the user row lock (SELECT ... FOR UPDATE). Database triggers (migration 002)
     refuse any other change to users.points, and make points_ledger and audit_log append-only.
   * Every ledger row has a UNIQUE ref, so one business event (a reservation, a refund, a penalty for one incident, a reversal of
     one row, one admin form submission) can never be booked twice, not even by two parallel requests.
   * Amounts are calculated on the server (settings table, reward catalogue). The only amount typed by a person is an
     administrator's adjustment, which is validated, limited, needs a reason and is audited in the same transaction.
   * Balances never go negative: spending, penalties and reversals are checked against the LOCKED available balance.
   * Reserved points = cost of the user's pending + approved requests (they already left the available balance).
*/

class LedgerError extends RuntimeException {}   /* message is safe to show to the user */

const LEDGER_KINDS = [
  'opening_balance' => 'Opening balance', 'earn' => 'Disposal earning', 'reserve' => 'Reward reservation', 'refund' => 'Refund',
  'penalty' => 'Penalty', 'adjustment' => 'Administrator adjustment', 'reversal' => 'Reversal',
];
const REVERSIBLE_KINDS = ['earn', 'penalty', 'adjustment'];   /* reservations/refunds follow the request lifecycle instead */

/* 'dev' = suggested DEVELOPMENT-ONLY amount, used only while the setting is empty and APP_ENV=development */
const PENALTY_TYPES = [
  'false_report'      => ['label' => 'Confirmed deliberate false report',      'setting' => 'penalty_false_report',      'dev' => 10],
  'disposal_cheating' => ['label' => 'Confirmed deliberate disposal cheating', 'setting' => 'penalty_disposal_cheating', 'dev' => 20],
];

/* Real-account earning switch. Phase 3 built the verified disposal-session backend (lib/disposal.php), but the PHYSICAL deposit
   verification sensor is not chosen, implemented or tested yet (PHYSICAL_VERIFICATION_TRUSTED is empty). Until it is, only
   simulated sessions earn, in development mode. Turn this on only together with a trusted, TESTED verification source. */
const VERIFIED_DISPOSAL_ENABLED = false;

/* key => [label, min, max, may be empty (= not configured)] */
const SETTINGS = [
  'points_bio'                => ['Biodegradable: points per accepted item', 0, 1000, false],
  'points_non'                => ['Non-biodegradable: points per accepted item', 0, 1000, false],
  'points_rec'                => ['Recyclable: points per accepted item', 0, 1000, false],
  'daily_earn_cap'            => ['Daily earning limit per student (0 = no limit)', 0, 100000, false],
  'penalty_false_report'      => ['Penalty: confirmed deliberate false report (empty = not configured)', 1, 100000, true],
  'penalty_disposal_cheating' => ['Penalty: confirmed deliberate disposal cheating (empty = not configured)', 1, 100000, true],
  'redeem_pending_days'       => ['Days a pending request waits for review before it expires', 1, 60, false],
  'redeem_claim_days'         => ['Days an approved reward can be claimed before it expires', 1, 60, false],
  /* Phase 3: disposal sessions (seconds / percent) */
  'disposal_detect_seconds'   => ['Bin: seconds to show the item after the card tap', 10, 600, false],
  'disposal_open_seconds'     => ['Bin: seconds for the bin to confirm a compartment opened', 5, 120, false],
  'disposal_deposit_seconds'  => ['Bin: seconds to drop the item once the compartment is open', 5, 300, false],
  'disposal_close_seconds'    => ['Bin: seconds for the bin to confirm the compartment closed', 5, 120, false],
  'classify_min_confidence'   => ['Bin: minimum classification confidence (percent)', 1, 100, false],
  'classify_max_attempts'     => ['Bin: refused classifications before a session ends', 1, 10, false],
  'availability_max_age_seconds' => ['Bin: seconds a compartment availability report stays valid', 30, 3600, false],
  /* Phase 4: ultrasonic fill level (percent of the calibrated depth) */
  'fill_full_percent'         => ['Bin: fill level at which a compartment counts as Full (percent)', 50, 100, false],
  'fill_release_percent'      => ['Bin: a Full compartment is Available again below this fill level (percent, lower than Full)', 10, 99, false],
];
const SETTING_DEFAULTS = ['points_bio' => '5', 'points_non' => '3', 'points_rec' => '10', 'daily_earn_cap' => '0', 'penalty_false_report' => '',
  'penalty_disposal_cheating' => '', 'redeem_pending_days' => '7', 'redeem_claim_days' => '7',
  'disposal_detect_seconds' => '60', 'disposal_open_seconds' => '20', 'disposal_deposit_seconds' => '30', 'disposal_close_seconds' => '20',
  'classify_min_confidence' => '60', 'classify_max_attempts' => '3', 'availability_max_age_seconds' => '300',
  'fill_full_percent' => '90', 'fill_release_percent' => '80'];

function settings_all($fresh = false) {
  global $pdo; static $c = null;
  if ($c === null || $fresh) { $c = SETTING_DEFAULTS; foreach (rows($pdo, 'SELECT k, v FROM settings') as $r) $c[$r['k']] = $r['v']; }
  return $c;
}
function setting_int($k) { $v = settings_all()[$k] ?? ''; return $v === '' ? null : (int)$v; }
function cat_points($cat) { return isset(CATS[$cat]) ? (int)(setting_int('points_' . $cat) ?? 0) : 0; }
/* null = not configured (production): the penalty cannot be applied until an administrator sets the amount */
function penalty_amount($type) {
  $p = PENALTY_TYPES[$type] ?? null;
  if (!$p) return null;
  $v = setting_int($p['setting']);
  if ($v !== null && $v > 0) return $v;
  return dev_mode() ? $p['dev'] : null;
}

/* ---------- transactions ---------- */
/* Runs $fn($pdo) in one transaction. Deadlocks / lock wait timeouts are retried (the whole function runs again). */
function tx(callable $fn) {
  global $pdo;
  for ($try = 1; ; $try++) {
    $pdo->beginTransaction();
    try { $res = $fn($pdo); $pdo->commit(); return $res; }
    catch (Throwable $e) {
      if ($pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable $x) {} }
      try { $pdo->exec('SET @segbin_ledger = NULL'); } catch (Throwable $x) {}
      $n = $e instanceof PDOException ? (int)($e->errorInfo[1] ?? 0) : 0;
      if (($n === 1213 || $n === 1205) && $try < 4) { usleep(random_int(20000, 150000)); continue; }
      throw $e;
    }
  }
}
function is_duplicate(Throwable $e, $key = null) {
  if (!($e instanceof PDOException) || (int)($e->errorInfo[1] ?? 0) !== 1062) return false;
  return $key === null || strpos((string)($e->errorInfo[2] ?? ''), $key) !== false;
}
function val($pdo, $sql, $p = []) { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchColumn(); }
function is_request_key($k) { return is_string($k) && preg_match('/^[a-f0-9]{32}$/', $k); }
function request_key() { return bin2hex(random_bytes(16)); }   /* one per rendered form: a repeated submission is detected */

function lock_user($pdo, $uid) {
  $u = rows($pdo, 'SELECT * FROM users WHERE id = ? FOR UPDATE', [(int)$uid])[0] ?? null;
  if (!$u) throw new LedgerError('Account not found.');
  return $u;
}
/* simulated accounts can never be touched in production */
function guard_sim_target($u) {
  if ((int)$u['is_simulated'] && !dev_mode()) throw new LedgerError('Simulated accounts can only be used in development mode.');
}

/* ---------- the ONLY function that changes a balance ----------
   Must run inside tx() with $user locked by lock_user(). $user['points'] is updated in place. Returns the ledger row id.
   $o: reason, requested, redeem_id, deposit_id, reverses_id, actor_id, actor_label */
function ledger_post($pdo, array &$user, $kind, $delta, $ref, array $o = []) {
  if (!$pdo->inTransaction()) throw new LogicException('ledger_post() needs a transaction');
  if (!isset(LEDGER_KINDS[$kind])) throw new LogicException('unknown ledger kind');
  $delta = (int)$delta;
  $new = (int)$user['points'] + $delta;
  if ($new < 0) throw new LedgerError('Not enough available points.');
  $actorId = $o['actor_id'] ?? null; $actorLabel = $o['actor_label'] ?? null;
  if ($actorId === null && $actorLabel === null && !empty($_SESSION['uid'])) $actorId = (int)$_SESSION['uid'];
  if ($actorLabel === null) $actorLabel = PHP_SAPI === 'cli' ? 'cli' : (($_SESSION['role'] ?? '') ?: 'system');
  $pdo->prepare('INSERT INTO points_ledger (user_id, kind, delta, balance_after, requested, ref, redeem_id, deposit_id, reverses_id, reason, actor_user_id, actor_label, is_simulated)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
      ->execute([(int)$user['id'], $kind, $delta, $new, $o['requested'] ?? null, substr((string)$ref, 0, 100), $o['redeem_id'] ?? null, $o['deposit_id'] ?? null,
                 $o['reverses_id'] ?? null, substr((string)($o['reason'] ?? ''), 0, 255), $actorId, substr($actorLabel, 0, 100), (int)$user['is_simulated']]);
  $id = (int)$pdo->lastInsertId();
  if ($delta !== 0) {
    $pdo->exec('SET @segbin_ledger = 1');
    $pdo->prepare('UPDATE users SET points = ? WHERE id = ?')->execute([$new, (int)$user['id']]);
    $pdo->exec('SET @segbin_ledger = NULL');
  }
  $user['points'] = $new;
  return $id;
}

/* available / reserved / lifetime earned / redeemed / penalties for one user */
function balances($pdo, $uid) {
  $k = []; $rev = [];
  foreach (rows($pdo, 'SELECT kind, SUM(delta) s FROM points_ledger WHERE user_id = ? GROUP BY kind', [$uid]) as $r) $k[$r['kind']] = (int)$r['s'];
  foreach (rows($pdo, 'SELECT o.kind, SUM(r.delta) s FROM points_ledger r JOIN points_ledger o ON o.id = r.reverses_id WHERE r.user_id = ? GROUP BY o.kind', [$uid]) as $r) $rev[$r['kind']] = (int)$r['s'];
  $legacy = (int)val($pdo, 'SELECT COALESCE(SUM(points), 0) FROM deposits WHERE user_id = ? AND ledger_id IS NULL', [$uid]);   /* earned before the ledger */
  $red = rows($pdo, "SELECT COALESCE(SUM(CASE WHEN status IN ('pending','approved') THEN cost END), 0) reserved, COALESCE(SUM(CASE WHEN status = 'claimed' THEN cost END), 0) redeemed FROM redeems WHERE user_id = ?", [$uid])[0];
  return [
    'available' => (int)val($pdo, 'SELECT points FROM users WHERE id = ?', [$uid]),
    'reserved'  => (int)$red['reserved'],
    'earned'    => ($k['earn'] ?? 0) + ($rev['earn'] ?? 0) + $legacy,
    'redeemed'  => (int)$red['redeemed'],
    'penalties' => -(($k['penalty'] ?? 0) + ($rev['penalty'] ?? 0)),
  ];
}

/* ---------- earning (disposals) ----------
   Called inside tx() with the user locked and the deposit row already inserted, ONLY by ds_finalize() (lib/disposal.php) for a
   COMPLETED disposal session with trusted verification. $ref = 'earn:session:<DS-reference>': UNIQUE, so one session can never
   be paid twice. Real accounts additionally need VERIFIED_DISPOSAL_ENABLED. Returns [ledger id or null, points awarded]. */
function ledger_earn($pdo, array &$user, $cat, $depositId, $ref = null) {
  if (!(int)$user['is_simulated'] && !VERIFIED_DISPOSAL_ENABLED) throw new LedgerError('Earning points for real accounts is disabled until verified disposal sessions exist (Phase 3).');
  if ((int)$user['is_simulated'] && !dev_mode()) throw new LedgerError('Simulated earnings exist only in development mode.');
  $pts = cat_points($cat);
  $cap = (int)(setting_int('daily_earn_cap') ?? 0);
  if ($cap > 0 && $pts > 0) {
    $today = (int)val($pdo, "SELECT COALESCE(SUM(delta), 0) FROM points_ledger WHERE user_id = ? AND kind = 'earn' AND created_at >= FROM_UNIXTIME(?)", [(int)$user['id'], strtotime('today')]);
    $pts = max(0, min($pts, $cap - $today));
  }
  if ($pts <= 0) return [null, 0];
  $id = ledger_post($pdo, $user, 'earn', $pts, $ref ?? ('earn:deposit:' . (int)$depositId),
    ['deposit_id' => (int)$depositId, 'reason' => CATS[$cat]['name'] . ' item accepted' . ((int)$user['is_simulated'] ? ' (simulated)' : '')]);
  return [$id, $pts];
}

/* ---------- re-authentication of the logged-in administrator (manual balance changes) ----------
   Checks the password against the database (the session alone is not enough). 5 wrong passwords in 15 minutes lock it. */
function admin_reauth($adminId, $password) {
  global $pdo;
  $bucket = 'reauth:' . (int)$adminId;
  if (throttle_count($pdo, $bucket, 900) >= 5) throw new LedgerError('Too many wrong passwords. Wait 15 minutes before trying again.');
  if ($password === '') throw new LedgerError('Enter your password to confirm it is you.');
  $hash = val($pdo, "SELECT password_hash FROM users WHERE id = ? AND role = 'admin' AND status = 'active'", [(int)$adminId]);
  if (!$hash || !password_verify($password, $hash)) { throttle_hit($pdo, $bucket); audit('reauth_failed', 'user', $adminId); throw new LedgerError('Wrong password. Nothing was changed.'); }
  throttle_clear($pdo, $bucket);
}

/* ---------- administrator adjustment ----------
   The caller (points.php) has already re-authenticated the administrator's password and checked the explicit confirmation. */
function ledger_adjust($adminId, $uid, $delta, $reason, $rk, $reauthenticated = false) {
  $delta = (int)$delta; $reason = trim((string)$reason);
  if (!is_request_key($rk)) throw new LedgerError('This form has expired. Reload the page and try again.');
  if ($delta === 0 || abs($delta) > 100000) throw new LedgerError('Enter a change between -100000 and 100000 (not 0).');
  if (strlen($reason) < 5) throw new LedgerError('Give a reason of at least 5 characters.');
  if ((int)$uid === (int)$adminId) throw new LedgerError('You cannot adjust your own balance. Ask another administrator.');
  try {
    return tx(function ($pdo) use ($uid, $delta, $reason, $rk, $reauthenticated) {
      $u = lock_user($pdo, $uid);
      guard_sim_target($u);
      if ($u['role'] !== 'student') throw new LedgerError('Points belong to student accounts only.');
      if ((int)$u['points'] + $delta < 0) throw new LedgerError('That would make the balance negative (available: ' . (int)$u['points'] . ').');
      $id = ledger_post($pdo, $u, 'adjustment', $delta, 'adj:' . $rk, ['reason' => $reason]);
      audit_tx('points_adjusted', 'user', $uid, ['delta' => $delta, 'balance_after' => (int)$u['points'], 'ledger_id' => $id, 'reason' => $reason] + ($reauthenticated ? ['reauthenticated' => true, 'confirmed' => true] : []));
      return (int)$u['points'];
    });
  } catch (PDOException $e) {
    if (is_duplicate($e)) throw new LedgerError('That adjustment was already recorded (repeated submission). Nothing was changed.');
    throw $e;
  }
}

/* ---------- penalty ----------
   Only after an administrator CONFIRMED deliberate misuse. Never automatic (hardware faults, sensor disagreement, abandoned
   sessions, failed detections and unverified disposals never call this). Capped at the available balance: never negative,
   never a debt. One penalty per user, type and incident reference. Requested and actual deduction are both recorded. */
function ledger_penalty($adminId, $uid, $type, $incident, $reason, $confirmed) {
  $incident = trim((string)$incident); $reason = trim((string)$reason);
  if (!isset(PENALTY_TYPES[$type])) throw new LedgerError('Choose a penalty type.');
  if (!$confirmed) throw new LedgerError('Tick the box to confirm that the misuse was verified as deliberate.');
  if (strlen($incident) < 3 || strlen($incident) > 60) throw new LedgerError('Enter the incident reference (3 to 60 characters), for example the report or deposit number.');
  if (strlen($reason) < 5) throw new LedgerError('Give a documented reason of at least 5 characters.');
  if ((int)$uid === (int)$adminId) throw new LedgerError('You cannot penalise your own account.');
  $amount = penalty_amount($type);
  if ($amount === null) throw new LedgerError('The amount for this penalty is not configured. Set it under Points settings first.');
  try {
    return tx(fn($pdo) => ledger_penalty_in($pdo, $uid, $type, $incident, $reason, $amount));
  } catch (PDOException $e) {
    if (is_duplicate($e)) throw new LedgerError('A penalty of this type was already recorded for that incident. Nothing was changed.');
    throw $e;
  }
}
/* the booking itself, inside the caller's transaction (inputs already validated). Also used by the full-bin report review
   (lib/bins.php) so the report decision and the penalty commit together. */
function ledger_penalty_in($pdo, $uid, $type, $incident, $reason, $amount, array $auditExtra = []) {
  $u = lock_user($pdo, $uid);
  guard_sim_target($u);
  if ($u['role'] !== 'student') throw new LedgerError('Penalties apply to student accounts only.');
  $actual = min($amount, (int)$u['points']);
  $ref = 'pen:' . $type . ':' . (int)$uid . ':' . sha1(strtolower($incident));
  $id = ledger_post($pdo, $u, 'penalty', -$actual, $ref, ['requested' => $amount,
    'reason' => PENALTY_TYPES[$type]['label'] . ' (incident ' . $incident . '): ' . $reason]);
  audit_tx('penalty_applied', 'user', $uid, ['type' => $type, 'incident' => $incident, 'requested' => $amount, 'actual' => $actual, 'ledger_id' => $id, 'reason' => $reason] + $auditExtra);
  return ['requested' => $amount, 'actual' => $actual, 'balance' => (int)$u['points'], 'ledger_id' => $id];
}

/* ---------- reversal of one ledger row (earning, penalty or adjustment), at most once ---------- */
function ledger_reverse($adminId, $entryId, $reason) {
  $reason = trim((string)$reason);
  if (strlen($reason) < 5) throw new LedgerError('Give a reason of at least 5 characters.');
  try {
    return tx(function ($pdo) use ($adminId, $entryId, $reason) {
      $e = rows($pdo, 'SELECT * FROM points_ledger WHERE id = ? FOR UPDATE', [(int)$entryId])[0] ?? null;
      if (!$e) throw new LedgerError('Ledger entry not found.');
      if (!in_array($e['kind'], REVERSIBLE_KINDS, true)) throw new LedgerError('Only earnings, penalties and adjustments can be reversed.');
      if ((int)$e['user_id'] === (int)$adminId) throw new LedgerError('You cannot reverse entries on your own account.');
      if (val($pdo, 'SELECT 1 FROM points_ledger WHERE reverses_id = ?', [$e['id']])) throw new LedgerError('That entry was already reversed.');
      $u = lock_user($pdo, $e['user_id']);
      guard_sim_target($u);
      $delta = -(int)$e['delta'];
      if ((int)$u['points'] + $delta < 0) throw new LedgerError('Reversing it would make the balance negative (available: ' . (int)$u['points'] . '). Nothing was changed.');
      $id = ledger_post($pdo, $u, 'reversal', $delta, 'rev:' . $e['id'], ['reverses_id' => (int)$e['id'], 'reason' => 'Reversal of #' . $e['id'] . ' (' . LEDGER_KINDS[$e['kind']] . '): ' . $reason]);
      audit_tx('ledger_reversed', 'ledger', $e['id'], ['user_id' => (int)$e['user_id'], 'kind' => $e['kind'], 'delta' => $delta, 'ledger_id' => $id, 'reason' => $reason]);
      return ['delta' => $delta, 'balance' => (int)$u['points']];
    });
  } catch (PDOException $e) {
    if (is_duplicate($e)) throw new LedgerError('That entry was already reversed.');
    throw $e;
  }
}

/* ---------- settings (administrator) ---------- */
function settings_save($in) {
  $clean = [];
  foreach (SETTINGS as $k => [$label, $min, $max, $empty]) {
    if (!array_key_exists($k, $in)) continue;
    $v = trim((string)$in[$k]);
    if ($v === '' && $empty) { $clean[$k] = ''; continue; }
    if (!preg_match('/^\d{1,6}$/', $v) || (int)$v < $min || (int)$v > $max) throw new LedgerError($label . ': enter a whole number from ' . $min . ' to ' . $max . ($empty ? ', or leave it empty' : '') . '.');
    $clean[$k] = (string)(int)$v;
  }
  $cur = settings_all(true);
  if ((int)($clean['fill_release_percent'] ?? $cur['fill_release_percent']) >= (int)($clean['fill_full_percent'] ?? $cur['fill_full_percent']))
    throw new LedgerError('The "Available again below" fill level must be lower than the Full fill level.');
  return tx(function ($pdo) use ($clean) {
    $old = []; foreach (rows($pdo, 'SELECT k, v FROM settings FOR UPDATE') as $r) $old[$r['k']] = $r['v'];
    $chg = [];
    foreach ($clean as $k => $v) {
      $was = $old[$k] ?? SETTING_DEFAULTS[$k];
      if ($was === $v) continue;
      $pdo->prepare('INSERT INTO settings (k, v, updated_by, updated_at) VALUES (?,?,?, NOW()) ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by), updated_at = NOW()')
          ->execute([$k, $v, (int)($_SESSION['uid'] ?? 0) ?: null]);
      $chg[$k] = [$was, $v];
    }
    if ($chg) audit_tx('settings_changed', 'settings', '', $chg);
    settings_all(true);
    return $chg;
  });
}

/* ---------- accounts: deactivate instead of delete ---------- */
function user_has_history($pdo, $uid) {
  foreach (['deposits', 'redeems', 'alerts', 'points_ledger'] as $t)
    if (val($pdo, "SELECT 1 FROM $t WHERE user_id = ? LIMIT 1", [$uid])) return true;
  return false;
}
/* Keeps every deposit, redemption, report, penalty and ledger row. The account can no longer log in; its card stays bound to it. */
function user_deactivate($uid, $reason, $selfService = false) {
  return tx(function ($pdo) use ($uid, $reason, $selfService) {
    $u = lock_user($pdo, $uid);
    if ($u['status'] === 'disabled' && $u['deactivated_at']) return false;
    $pdo->prepare("UPDATE users SET status = 'disabled', deactivated_at = NOW(), deactivated_by = ? WHERE id = ?")->execute([(int)($_SESSION['uid'] ?? 0) ?: null, $uid]);
    audit_tx($selfService ? 'account_self_deactivated' : 'user_deactivated', 'user', $uid,
      ['role' => $u['role'], 'points_kept' => (int)$u['points'], 'reason' => substr((string)$reason, 0, 200)]);
    return true;
  });
}

/* ---------- reconciliation: every check returns the rows that are WRONG (empty = consistent) ---------- */
function reconcile($pdo) {
  return [
    'Cached balance differs from the ledger sum' => rows($pdo, 'SELECT u.id, u.full_name, u.points cached, COALESCE(l.s, 0) ledger FROM users u
        LEFT JOIN (SELECT user_id, SUM(delta) s FROM points_ledger GROUP BY user_id) l ON l.user_id = u.id WHERE u.points <> COALESCE(l.s, 0)'),
    'Last balance_after differs from the cached balance' => rows($pdo, 'SELECT u.id, u.full_name, u.points cached, l.balance_after FROM users u
        JOIN points_ledger l ON l.id = (SELECT MAX(id) FROM points_ledger x WHERE x.user_id = u.id) WHERE l.balance_after <> u.points'),
    'Ledger rows of accounts that no longer exist' => rows($pdo, 'SELECT l.user_id, COUNT(*) n FROM points_ledger l LEFT JOIN users u ON u.id = l.user_id WHERE u.id IS NULL GROUP BY l.user_id'),
    'Request without its reservation row' => rows($pdo, "SELECT r.reference FROM redeems r WHERE r.legacy = 0 AND NOT EXISTS (SELECT 1 FROM points_ledger l WHERE l.kind = 'reserve' AND l.redeem_id = r.id)"),
    'Refund count wrong for a request' => rows($pdo, "SELECT r.reference, r.status, COUNT(l.id) refunds FROM redeems r LEFT JOIN points_ledger l ON l.kind = 'refund' AND l.redeem_id = r.id
        GROUP BY r.id, r.reference, r.status, r.refunded_at HAVING COUNT(l.id) <> (r.refunded_at IS NOT NULL)"),
    'Refunded request in a state that keeps the points' => rows($pdo, "SELECT reference, status FROM redeems WHERE refunded_at IS NOT NULL AND status NOT IN ('rejected','cancelled','expired')"),
    'Reserved stock differs from open requests' => rows($pdo, "SELECT w.code, w.stock_reserved, COALESCE(SUM(r.stock_pool = 'real'), 0) real_open, w.sim_stock_reserved, COALESCE(SUM(r.stock_pool = 'sim'), 0) sim_open
        FROM rewards w LEFT JOIN redeems r ON r.reward_id = w.code AND r.stock_held = 1 AND r.status IN ('pending','approved')
        GROUP BY w.id, w.code, w.stock_reserved, w.sim_stock_reserved HAVING w.stock_reserved <> real_open OR w.sim_stock_reserved <> sim_open"),
    'Simulated flag mismatch between ledger and account' => rows($pdo, 'SELECT l.id, l.user_id FROM points_ledger l JOIN users u ON u.id = l.user_id WHERE l.is_simulated <> u.is_simulated'),
  ];
}
