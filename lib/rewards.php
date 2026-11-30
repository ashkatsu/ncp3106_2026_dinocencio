<?php
/* Phase 2: reward catalogue, inventory and the redemption lifecycle. Included by config.php.

   Lifecycle, enforced here on the server inside ONE transaction with the request row locked:
       pending  --approve-->  approved  --claim-->  claimed            (claimed is final: never refunded automatically)
       pending  --reject-->   rejected      (administrator)
       pending  --cancel-->   cancelled     (the student who asked, or an administrator)
       approved --cancel-->   cancelled     (administrator only)
       pending / approved --expire--> expired   (when expires_at has passed: background job, page loads, or an administrator)
   rejected / cancelled / expired give the reserved points back with ONE 'refund' ledger row (UNIQUE per request, so a refund
   can never happen twice) and put a reserved unit of stock back on the shelf. Old 'declined' rows (before Phase 2) are
   treated as rejected; they were already refunded by the old code.

   Inventory: a request reserves one unit (available -1, reserved +1). Claiming hands it out (reserved -1). A refund puts it
   back (reserved -1, available +1). Real accounts use the real stock; simulated accounts use the separate simulated stock.
   Lock order: request row -> user row -> reward row (a new request: user row -> reward row). */

const REDEEM_STATES = [
  'pending' => ['Pending review', 'warn'], 'approved' => ['Approved: ready to claim', 'ok'], 'claimed' => ['Claimed', 'ok'],
  'rejected' => ['Rejected', 'bad'], 'declined' => ['Rejected', 'bad'], 'cancelled' => ['Cancelled', ''], 'expired' => ['Expired', ''],
];
const REDEEM_MOVES = [
  'approve' => ['from' => ['pending'], 'to' => 'approved', 'who' => 'admin'],
  'reject'  => ['from' => ['pending'], 'to' => 'rejected', 'who' => 'admin', 'refund' => true],
  'cancel'  => ['from' => ['pending', 'approved'], 'to' => 'cancelled', 'who' => 'owner_or_admin', 'refund' => true],
  'claim'   => ['from' => ['approved'], 'to' => 'claimed', 'who' => 'admin'],
  'expire'  => ['from' => ['pending', 'approved'], 'to' => 'expired', 'who' => 'system_or_admin', 'refund' => true],
];

function stock_cols($pool) { return $pool === 'sim' ? ['sim_stock_available', 'sim_stock_reserved'] : ['stock_available', 'stock_reserved']; }
function user_pool($u) { return (int)$u['is_simulated'] ? 'sim' : 'real'; }

/* development-only rewards: only simulated accounts in development mode ever see or redeem them */
function reward_visible_to($w, $u) {
  if (!(int)$w['active']) return false;
  if ((int)$w['dev_only']) return dev_mode() && (int)$u['is_simulated'];
  return true;
}
function catalog_for($pdo, $u) {
  [$a] = stock_cols(user_pool($u));
  return array_values(array_filter(rows($pdo, "SELECT *, $a AS stock FROM rewards WHERE active = 1 ORDER BY sort, cost, id"), fn($w) => reward_visible_to($w, $u)));
}
/* the next reward a user is working toward: [name, cost, pct, need], or null when every reward is within reach */
function next_reward($pts) {
  global $pdo; static $list = null;
  if ($list === null) $list = rows($pdo, 'SELECT name, cost FROM rewards WHERE active = 1 AND dev_only = 0 ORDER BY cost, id');
  foreach ($list as $r)
    if ($pts < (int)$r['cost']) return ['name' => $r['name'], 'cost' => (int)$r['cost'], 'pct' => (int)round($pts / max(1, (int)$r['cost']) * 100), 'need' => (int)$r['cost'] - $pts];
  return null;
}
function new_reference() { $c = ''; for ($i = 0; $i < 8; $i++) $c .= CODE_ALPHABET[random_int(0, strlen(CODE_ALPHABET) - 1)]; return 'RD-' . $c; }

/* ---------- a student asks for a reward: reserve points and one unit of stock, atomically ---------- */
function redeem_request($uid, $code, $rk) {
  if (!is_request_key($rk)) throw new LedgerError('This page has expired. Reload it and try again.');
  for ($attempt = 0; ; $attempt++) {
    try {
      return tx(function ($pdo) use ($uid, $code, $rk) {
        $u = lock_user($pdo, $uid);
        if ($u['status'] !== 'active' || $u['role'] !== 'student') throw new LedgerError('Only active student accounts can redeem rewards.');
        guard_sim_target($u);
        /* a repeated submission (double click, back button, replay): checked under the user lock, before anything else.
           The UNIQUE key on request_key is the last line of defence. */
        if (val($pdo, 'SELECT 1 FROM redeems WHERE request_key = ?', [$rk])) throw new LedgerError('That request was already submitted. Nothing was reserved twice.');
        $w = rows($pdo, 'SELECT * FROM rewards WHERE code = ? FOR UPDATE', [(string)$code])[0] ?? null;
        if (!$w || !reward_visible_to($w, $u)) throw new LedgerError('That reward is not available.');
        $pool = user_pool($u); [$a, $r] = stock_cols($pool);
        if ((int)$w[$a] < 1) throw new LedgerError($w['name'] . ' is out of stock.');
        $cost = (int)$w['cost'];
        if ((int)$u['points'] < $cost) throw new LedgerError('You do not have enough available points for ' . $w['name'] . ' yet.');
        $ref = new_reference();
        $pdo->prepare("INSERT INTO redeems (user_id, reward_id, reward, cost, status, reference, request_key, is_simulated, stock_held, stock_pool, expires_at)
                       VALUES (?,?,?,?, 'pending', ?,?,?, 1, ?, DATE_ADD(NOW(), INTERVAL ? DAY))")
            ->execute([(int)$uid, $w['code'], $w['name'], $cost, $ref, $rk, (int)$u['is_simulated'], $pool, (int)(setting_int('redeem_pending_days') ?? 7)]);
        $rid = (int)$pdo->lastInsertId();
        ledger_post($pdo, $u, 'reserve', -$cost, 'reserve:' . $ref, ['redeem_id' => $rid, 'reason' => 'Reserved for ' . $w['name'] . ' (' . $ref . ')']);
        $s = $pdo->prepare("UPDATE rewards SET $a = $a - 1, $r = $r + 1 WHERE id = ? AND $a >= 1");
        $s->execute([$w['id']]);
        if ($s->rowCount() !== 1) throw new LedgerError($w['name'] . ' is out of stock.');
        audit_tx('redeem_requested', 'redeem', $ref, ['reward' => $w['code'], 'cost' => $cost, 'pool' => $pool]);
        return ['reference' => $ref, 'name' => $w['name'], 'cost' => $cost];
      });
    } catch (PDOException $e) {
      if (is_duplicate($e, 'request_key')) throw new LedgerError('That request was already submitted. Nothing was reserved twice.');
      if (is_duplicate($e, 'redeems_reference') && $attempt < 3) continue;   /* astronomically rare reference collision: new reference */
      throw $e;
    }
  }
}

/* ---------- every other state change ----------
   $o: actor => ['id' => .., 'role' => 'admin'|'student'] (omit for the background expiry job), reason => text */
function redeem_move($id, $move, array $o = []) {
  $m = REDEEM_MOVES[$move] ?? null;
  if (!$m) throw new LedgerError('Unknown action.');
  $actor = $o['actor'] ?? null;
  $reason = substr(trim((string)($o['reason'] ?? '')), 0, 255);
  return tx(function ($pdo) use ($id, $move, $m, $actor, $reason, $o) {
    $r = rows($pdo, 'SELECT *, (expires_at IS NOT NULL AND expires_at <= NOW()) AS due FROM redeems WHERE id = ? FOR UPDATE', [(int)$id])[0] ?? null;
    if (!$r) throw new LedgerError('Request not found.');
    $system = $actor === null;
    $isAdmin = !$system && $actor['role'] === 'admin';
    $isOwner = !$system && $actor['role'] === 'student' && (int)$actor['id'] === (int)$r['user_id'];
    $allowed = ['admin' => $isAdmin, 'owner_or_admin' => $isAdmin || $isOwner, 'system_or_admin' => $system || $isAdmin][$m['who']];
    if (!$allowed) throw new LedgerError('You are not allowed to do that.');
    $label = strtolower(REDEEM_STATES[$r['status']][0] ?? $r['status']);
    if (!in_array($r['status'], $m['from'], true)) throw new LedgerError('Request ' . $r['reference'] . ' is already ' . $label . '.');
    if ($isOwner && !$isAdmin && $r['status'] !== 'pending') throw new LedgerError('Only pending requests can be cancelled. Ask the administrator.');
    if ((int)$r['is_simulated'] && !dev_mode() && !$system) throw new LedgerError('Simulated requests can only be handled in development mode.');
    $due = (int)$r['due'] === 1;
    if (($move === 'approve' || $move === 'claim') && $due) throw new LedgerError('Request ' . $r['reference'] . ' has expired. It will be closed and refunded automatically.');
    /* an administrator may also close a pre-Phase-2 approval that has no expiry date (it may or may not have been handed out) */
    if ($move === 'expire' && !$due && !($isAdmin && (int)$r['legacy'] && $r['status'] === 'approved' && $r['expires_at'] === null))
      throw new LedgerError('Request ' . $r['reference'] . ' is not due to expire yet.');
    /* LEGACY APPROVAL (approved before Phase 2, no expiry date): the item may already have been handed out under the old
       system, which recorded no claim. Giving the points back is allowed only when an administrator explicitly confirms that
       it was NOT handed out and says how they know. Otherwise the administrator marks it claimed (no ledger movement). */
    $legacyOpen = (int)$r['legacy'] && $r['status'] === 'approved' && $r['expires_at'] === null;
    if ($legacyOpen && !empty($m['refund'])) {
      if (empty($o['legacy_not_handed_out'])) throw new LedgerError('Request ' . $r['reference'] . ' is a legacy approval from before Phase 2. Refund it only after confirming the reward was NOT handed out (tick the confirmation box), otherwise use Mark claimed.');
      if (strlen($reason) < 5) throw new LedgerError('Legacy approval ' . $r['reference'] . ': give the reason / how it was confirmed that the reward was not handed out (at least 5 characters).');
    }

    $by = $system ? null : (int)$actor['id'];
    $pool = $r['stock_pool'] === 'sim' ? 'sim' : 'real'; [$a, $res] = stock_cols($pool);
    $detail = ['user_id' => (int)$r['user_id'], 'reward' => $r['reward_id'], 'cost' => (int)$r['cost'], 'from' => $r['status'], 'to' => $m['to']];
    if ($legacyOpen) $detail['legacy_approval'] = $move === 'claim' ? 'confirmed handed out' : 'confirmed NOT handed out';

    if ($move === 'approve') {
      $pdo->prepare("UPDATE redeems SET status = 'approved', approved_at = NOW(), approved_by = ?, decided_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id = ? AND status = 'pending'")
          ->execute([$by, (int)(setting_int('redeem_claim_days') ?? 7), $r['id']]);
    } elseif ($move === 'claim') {
      $pdo->prepare("UPDATE redeems SET status = 'claimed', claimed_at = NOW(), claimed_by = ? WHERE id = ? AND status = 'approved'")->execute([$by, $r['id']]);
      if ((int)$r['stock_held']) {
        $s = $pdo->prepare("UPDATE rewards SET $res = $res - 1 WHERE code = ? AND $res >= 1"); $s->execute([$r['reward_id']]);
        if ($s->rowCount() !== 1) throw new RuntimeException('reserved stock missing for ' . $r['reference']);
      }
    } else {   /* rejected, cancelled, expired: refund exactly once */
      $u = rows($pdo, 'SELECT * FROM users WHERE id = ? FOR UPDATE', [(int)$r['user_id']])[0] ?? null;
      $pdo->prepare('UPDATE redeems SET status = ?, closed_at = NOW(), closed_by = ?, close_reason = ?, refunded_at = ' . ($u ? 'NOW()' : 'NULL') . ', decided_at = COALESCE(decided_at, NOW()) WHERE id = ? AND status = ?')
          ->execute([$m['to'], $by, $reason, $r['id'], $r['status']]);
      if ($u) {
        ledger_post($pdo, $u, 'refund', (int)$r['cost'], 'refund:' . $r['reference'], ['redeem_id' => (int)$r['id'],
          'reason' => ucfirst($m['to']) . ': ' . $r['reward'] . ' (' . $r['reference'] . ')' . ($reason !== '' ? ' - ' . $reason : ''),
          'actor_id' => $by, 'actor_label' => $system ? 'system' : null]);
        $detail['points_returned'] = (int)$r['cost'];
      } else $detail['points_returned'] = 0;   /* account was deleted before Phase 2: nothing to give back */
      if ((int)$r['stock_held']) {
        $s = $pdo->prepare("UPDATE rewards SET $a = $a + 1, $res = $res - 1 WHERE code = ? AND $res >= 1"); $s->execute([$r['reward_id']]);
        if ($s->rowCount() !== 1) throw new RuntimeException('reserved stock missing for ' . $r['reference']);
        $detail['stock_returned'] = 1;
      }
      if ($reason !== '') $detail['reason'] = $reason;
    }
    audit_tx('redeem_' . $m['to'], 'redeem', $r['reference'], $detail, $by, $system ? 'system' : null);
    return ['reference' => $r['reference'], 'reward' => $r['reward'], 'cost' => (int)$r['cost'], 'to' => $m['to']];
  });
}

/* ---------- expiry: idempotent, safe to run from several places at once ----------
   Each due request is expired in its own transaction with its row locked; one that was claimed, cancelled or expired a moment
   earlier by someone else is simply skipped. Returns how many were expired. */
function redeem_expire_due($limit = 100) {
  global $pdo; $n = 0;
  foreach (rows($pdo, "SELECT id, status FROM redeems WHERE status IN ('pending','approved') AND expires_at IS NOT NULL AND expires_at <= NOW() ORDER BY expires_at LIMIT " . max(1, (int)$limit)) as $r) {
    try {
      redeem_move($r['id'], 'expire', ['reason' => $r['status'] === 'pending' ? 'not reviewed in time' : 'not claimed in time']);
      $n++;
    } catch (LedgerError $e) { /* already handled by a parallel request */ }
  }
  return $n;
}

/* ---------- catalogue and inventory (administrators) ---------- */
function reward_input($in) {
  $name = trim((string)($in['name'] ?? '')); $desc = trim((string)($in['description'] ?? ''));
  $cost = trim((string)($in['cost'] ?? '')); $sort = (int)($in['sort'] ?? 0);
  if (strlen($name) < 2 || strlen($name) > 100) throw new LedgerError('Name: 2 to 100 characters.');
  if (strlen($desc) > 255) throw new LedgerError('Description: at most 255 characters.');
  if (!preg_match('/^\d{1,6}$/', $cost) || (int)$cost < 1 || (int)$cost > 100000) throw new LedgerError('Required points: a whole number from 1 to 100000.');
  return ['name' => $name, 'description' => $desc, 'cost' => (int)$cost, 'sort' => max(-999, min(999, $sort))];
}
/* edit name/description/price/order. Requests keep their own snapshot of name and price, so history never changes. */
function reward_save($id, $in) {
  $v = reward_input($in);
  $devOnly = !empty($in['dev_only']) ? 1 : 0;
  return tx(function ($pdo) use ($id, $v, $devOnly) {
    if ($id) {
      $w = rows($pdo, 'SELECT * FROM rewards WHERE id = ? FOR UPDATE', [(int)$id])[0] ?? null;
      if (!$w) throw new LedgerError('Reward not found.');
      if ((int)$w['dev_only'] && !dev_mode()) throw new LedgerError('Development-only rewards can only be edited in development mode.');
      $chg = [];
      foreach ($v as $k => $x) if ((string)$w[$k] !== (string)$x) $chg[$k] = [is_int($x) ? (int)$w[$k] : $w[$k], $x];
      if (!$chg) return $w['code'];
      $pdo->prepare('UPDATE rewards SET name = ?, description = ?, cost = ?, sort = ? WHERE id = ?')->execute([$v['name'], $v['description'], $v['cost'], $v['sort'], $w['id']]);
      audit_tx('reward_updated', 'reward', $w['code'], $chg);
      return $w['code'];
    }
    if ($devOnly && !dev_mode()) throw new LedgerError('Development-only rewards can only be created in development mode.');
    $code = 'r' . bin2hex(random_bytes(4));
    $pdo->prepare('INSERT INTO rewards (code, name, description, cost, sort, dev_only, active) VALUES (?,?,?,?,?,?,1)')->execute([$code, $v['name'], $v['description'], $v['cost'], $v['sort'], $devOnly]);
    audit_tx('reward_created', 'reward', $code, $v + ['dev_only' => $devOnly]);
    return $code;
  });
}
function reward_set_active($id, $on) {
  return tx(function ($pdo) use ($id, $on) {
    $w = rows($pdo, 'SELECT * FROM rewards WHERE id = ? FOR UPDATE', [(int)$id])[0] ?? null;
    if (!$w) throw new LedgerError('Reward not found.');
    if ((int)$w['dev_only'] && !dev_mode()) throw new LedgerError('Development-only rewards can only be changed in development mode.');
    if ((int)$w['active'] === (int)(bool)$on) return false;
    $pdo->prepare('UPDATE rewards SET active = ? WHERE id = ?')->execute([(int)(bool)$on, $w['id']]);
    audit_tx($on ? 'reward_activated' : 'reward_deactivated', 'reward', $w['code']);
    return true;
  });
}
/* add (+) or remove (-) units of available stock. Reserved units belong to open requests and are never changed here. */
function reward_stock($id, $pool, $delta, $reason) {
  $delta = (int)$delta; $reason = trim((string)$reason); $pool = $pool === 'sim' ? 'sim' : 'real';
  if ($pool === 'sim' && !dev_mode()) throw new LedgerError('Simulated stock exists only in development mode.');
  if ($delta === 0 || abs($delta) > 10000) throw new LedgerError('Enter a stock change between -10000 and 10000 (not 0).');
  if (strlen($reason) < 3) throw new LedgerError('Give a reason (for example "delivery counted at the booth").');
  return tx(function ($pdo) use ($id, $pool, $delta, $reason) {
    $w = rows($pdo, 'SELECT * FROM rewards WHERE id = ? FOR UPDATE', [(int)$id])[0] ?? null;
    if (!$w) throw new LedgerError('Reward not found.');
    if ((int)$w['dev_only'] && $pool === 'real') throw new LedgerError('Development-only rewards have simulated stock only.');
    [$a] = stock_cols($pool);
    $new = (int)$w[$a] + $delta;
    if ($new < 0) throw new LedgerError('Only ' . (int)$w[$a] . ' unit(s) are available; reserved units cannot be removed.');
    $pdo->prepare("UPDATE rewards SET $a = ?" . ($pool === 'real' ? ', stock_confirmed_at = NOW(), stock_confirmed_by = ?' : '') . ' WHERE id = ?')
        ->execute($pool === 'real' ? [$new, (int)($_SESSION['uid'] ?? 0) ?: null, $w['id']] : [$new, $w['id']]);
    audit_tx('reward_stock_changed', 'reward', $w['code'], ['pool' => $pool, 'delta' => $delta, 'available_before' => (int)$w[$a], 'available_after' => $new, 'reason' => $reason]);
    return $new;
  });
}
/* only a reward that no request ever referenced can be deleted; otherwise deactivate it */
function reward_delete($id) {
  return tx(function ($pdo) use ($id) {
    $w = rows($pdo, 'SELECT * FROM rewards WHERE id = ? FOR UPDATE', [(int)$id])[0] ?? null;
    if (!$w) throw new LedgerError('Reward not found.');
    if (val($pdo, 'SELECT 1 FROM redeems WHERE reward_id = ? LIMIT 1', [$w['code']])) throw new LedgerError('This reward has redemption history, so it cannot be deleted. Deactivate it instead.');
    if ((int)$w['stock_reserved'] || (int)$w['sim_stock_reserved']) throw new LedgerError('This reward has reserved stock. It cannot be deleted.');
    if ((int)$w['dev_only'] && !dev_mode()) throw new LedgerError('Development-only rewards can only be changed in development mode.');
    $pdo->prepare('DELETE FROM rewards WHERE id = ?')->execute([$w['id']]);
    audit_tx('reward_deleted', 'reward', $w['code'], ['name' => $w['name'], 'cost' => (int)$w['cost'], 'stock_available' => (int)$w['stock_available']]);
    return true;
  });
}
