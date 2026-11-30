<?php
/* Administrator: points settings, audited balance adjustments, penalties, the points ledger (with reversals) and reconciliation.
   All changes are made by lib/ledger.php inside one transaction together with their audit row. */
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_admin();
$me = actor();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $act = $_POST['act'] ?? '';
  $u = (int)($_POST['user_id'] ?? 0);
  try {
    switch ($act) {
      case 'settings':
        $chg = settings_save(array_intersect_key($_POST, SETTINGS));
        go('points.php#settings', $chg ? 'Settings saved (' . count($chg) . ' changed).' : 'Nothing changed.');
      case 'adjust':   /* manual balance change: password re-authentication + explicit confirmation + reason, audited atomically */
        admin_reauth($me['id'], (string)($_POST['password'] ?? ''));
        if (($_POST['confirm'] ?? '') !== '1') throw new LedgerError('Tick the box to confirm this balance change.');
        $bal = ledger_adjust($me['id'], $u, (int)($_POST['delta'] ?? 0), $_POST['reason'] ?? '', $_POST['rk'] ?? '', true);
        go('points.php?u=' . $u . '#ledger', 'Adjustment recorded. New available balance: ' . $bal . '.');
      case 'penalty':
        $p = ledger_penalty($me['id'], $u, $_POST['type'] ?? '', $_POST['incident'] ?? '', $_POST['reason'] ?? '', !empty($_POST['confirmed']));
        go('points.php?u=' . $u . '#ledger', 'Penalty recorded: requested ' . $p['requested'] . ', deducted ' . $p['actual'] . ' (capped at the available balance). New balance: ' . $p['balance'] . '.');
      case 'reverse':
        $r = ledger_reverse($me['id'], (int)($_POST['entry'] ?? 0), $_POST['reason'] ?? '');
        go('points.php?u=' . $u . '#ledger', 'Entry reversed (' . ($r['delta'] >= 0 ? '+' : '') . $r['delta'] . '). New balance: ' . $r['balance'] . '.');
    }
  } catch (LedgerError $e) { go('points.php' . ($u ? '?u=' . $u : '') . '#' . ($act === 'settings' ? 'settings' : ($act === 'reverse' ? 'ledger' : 'adjust')), $e->getMessage(), false); }
  go('points.php', 'Unknown action.', false);
}

$set = settings_all(true);
$students = rows($pdo, "SELECT id, full_name, rfid, points, status, is_simulated FROM users WHERE role = 'student'" . (dev_mode() ? '' : ' AND is_simulated = 0') . ' ORDER BY full_name');
$fu = (int)($_GET['u'] ?? 0);
$sel = null; foreach ($students as $s) if ((int)$s['id'] === $fu) $sel = $s;
$bal = $sel ? balances($pdo, $fu) : null;
$where = 'WHERE 1' . sim_filter('l.user_id') . ($sel ? ' AND l.user_id = ' . $fu : '');
$ledger = rows($pdo, "SELECT l.*, u.full_name, (SELECT r.id FROM points_ledger r WHERE r.reverses_id = l.id) reversed_by, a.full_name actor_name
  FROM points_ledger l LEFT JOIN users u ON u.id = l.user_id LEFT JOIN users a ON a.id = l.actor_user_id $where ORDER BY l.id DESC LIMIT 300");
$recon = reconcile($pdo);
$problems = array_sum(array_map('count', $recon));
$tot = rows($pdo, "SELECT COALESCE(SUM(l.delta), 0) ledger, (SELECT COALESCE(SUM(points), 0) FROM users u WHERE 1" . (dev_mode() ? '' : ' AND u.is_simulated = 0') . ") cached, COUNT(*) n FROM points_ledger l WHERE 1" . sim_filter('l.user_id'))[0];

shell_open([
  'title' => 'Points and penalties', 'user' => $_SESSION['name'] ?? 'Admin', 'role' => 'admin',
  'nav' => [
    ['link', 'Dashboard', 'home', 'admin.php'],
    ['settings', 'Points settings', 'chart'],
    ['adjust', 'Adjust or penalise', 'user'],
    ['ledger', 'Points ledger', 'list'],
    ['recon', 'Reconciliation', 'check', $problems],
    ['link', 'Rewards and stock', 'gift', 'rewards.php'],
    ['link', 'Audit history', 'book', 'audit.php'],
  ],
]);
$opts = function ($selId) use ($students) {
  $o = '<option value="">Choose a student</option>';
  foreach ($students as $s) $o .= '<option value="' . (int)$s['id'] . '"' . ((int)$s['id'] === $selId ? ' selected' : '') . '>' . h($s['full_name']) . ' &middot; ' . h($s['rfid']) . ' &middot; ' . (int)$s['points'] . ' pts' . ($s['status'] !== 'active' ? ' (' . h($s['status']) . ')' : '') . ($s['is_simulated'] ? ' (simulated)' : '') . '</option>';
  return $o;
};
?>

<section class="view g12" id="v-settings" data-title="Points settings" data-sub="Values are used by the server for every new transaction. Changes are audited; past transactions keep their amounts.">
  <form class="card s8 stack" method="post" action="points.php">
    <h3>Settings</h3>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="settings">
    <div class="fgrid">
      <?php foreach (SETTINGS as $k => [$label, $min, $max, $empty]): ?>
      <label class="fld"><?= h($label) ?><input name="<?= h($k) ?>" value="<?= h($set[$k] ?? '') ?>" inputmode="numeric" <?= $empty ? '' : 'required' ?> pattern="\d*"></label>
      <?php endforeach; ?>
    </div>
    <div><button class="btn sm" type="submit">Save settings</button></div>
  </form>
  <div class="card s4 stack">
    <h3>Notes</h3>
    <p class="hint">Points per category apply to <b>verified</b> disposals (Phase 3). Until then only simulated accounts earn, through the development simulator.</p>
    <p class="hint">Daily limit: 0 means no limit. When set, earnings above the limit on the same day are not paid.</p>
    <p class="hint">Penalty amounts are empty (not configured) until you enter them.<?= dev_mode() ? ' In development mode the suggested values 10 and 20 are used while they are empty.' : ' A penalty cannot be applied while its amount is empty.' ?></p>
    <p class="hint">Expiry: pending requests expire after the first value, approved but unclaimed rewards after the second (counted from approval). Expired requests are refunded once.</p>
  </div>
</section>

<section class="view g12" id="v-adjust" data-title="Adjust or penalise" data-sub="Every change needs a reason, is recorded in the ledger and the audit log, and can never make a balance negative.">
  <form class="card s6 stack" method="post" action="points.php">
    <h3>Balance adjustment</h3>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="adjust"><input type="hidden" name="rk" value="<?= h(request_key()) ?>">
    <label class="fld">Student<select name="user_id" required><?= $opts($fu) ?></select></label>
    <label class="fld">Change (+ adds, - removes available points)<input name="delta" type="number" min="-100000" max="100000" required></label>
    <label class="fld">Reason (kept in the history)<input name="reason" minlength="5" maxlength="255" required placeholder="for example: correction of a lost deposit on 12 Nov"></label>
    <label class="fld">Your password (required for every manual change)<input name="password" type="password" autocomplete="current-password" required></label>
    <label class="hint"><input type="checkbox" name="confirm" value="1" required> I confirm this change to the student's available points.</label>
    <div><button class="btn sm" type="submit">Record adjustment</button></div>
    <p class="hint">You cannot adjust your own account. Submitting the same form twice records it once. Every adjustment is written to the ledger and the audit history together.</p>
  </form>
  <form class="card s6 stack" method="post" action="points.php">
    <h3>Penalty</h3>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="penalty">
    <label class="fld">Student<select name="user_id" required><?= $opts($fu) ?></select></label>
    <label class="fld">Type<select name="type" required>
      <?php foreach (PENALTY_TYPES as $k => $p): $amt = penalty_amount($k); ?>
      <option value="<?= h($k) ?>"<?= $amt === null ? ' disabled' : '' ?>><?= h($p['label']) ?>: <?= $amt === null ? 'not configured' : $amt . ' points' ?></option>
      <?php endforeach; ?></select></label>
    <label class="fld">Incident reference<input name="incident" minlength="3" maxlength="60" required placeholder="report or deposit number"></label>
    <label class="fld">Documented reason<input name="reason" minlength="5" maxlength="255" required></label>
    <label class="fld check"><input type="checkbox" name="confirmed" value="1" required> I verified that this misuse was deliberate.</label>
    <div><button class="btn sm danger" type="submit">Apply penalty</button></div>
    <p class="hint">Never for hardware faults, sensor disagreement, abandoned sessions, failed detections or unverified disposals. The deduction is capped at the available balance (no negative balance, no debt); requested and actual amounts are both recorded. One penalty per type and incident.</p>
  </form>
</section>

<section class="view v-full" id="v-ledger" data-title="Points ledger" data-sub="Append-only history of every balance change. Earnings, penalties and adjustments can be reversed once.">
  <div class="card">
    <h3>Ledger <small><?= count($ledger) ?> shown</small></h3>
    <form class="toolbar" method="get" action="points.php#ledger">
      <select class="sel" name="u" onchange="this.form.submit()" aria-label="Filter by student"><option value="0">All students</option>
        <?php foreach ($students as $s): ?><option value="<?= (int)$s['id'] ?>" <?= $fu === (int)$s['id'] ? 'selected' : '' ?>><?= h($s['full_name']) ?></option><?php endforeach; ?></select>
      <?php if ($bal): ?><span class="pill ok">Available <?= $bal['available'] ?></span><span class="pill warn">Reserved <?= $bal['reserved'] ?></span><span class="pill">Earned <?= $bal['earned'] ?></span><span class="pill">Redeemed <?= $bal['redeemed'] ?></span><span class="pill bad">Penalties <?= $bal['penalties'] ?></span><?php endif; ?>
    </form>
    <?php if ($ledger): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>#</th><th>Time</th><th>Student</th><th>Type</th><th>Change</th><th>Balance</th><th>Reason</th><th>By</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($ledger as $l): ?>
        <tr>
          <td><?= (int)$l['id'] ?></td><td><?= h(fmt_time($l['created_at'])) ?></td><td><?= h($l['full_name'] ?? ('#' . $l['user_id'])) ?><?= $l['is_simulated'] ? ' <small>(simulated)</small>' : '' ?></td>
          <td><?= h(LEDGER_KINDS[$l['kind']] ?? $l['kind']) ?></td>
          <td class="<?= $l['delta'] >= 0 ? 'pos' : 'neg' ?>"><?= ($l['delta'] > 0 ? '+' : '') . (int)$l['delta'] ?><?= $l['requested'] !== null ? '<br><small>requested ' . (int)$l['requested'] . '</small>' : '' ?></td>
          <td><?= (int)$l['balance_after'] ?></td><td><small><?= h($l['reason']) ?></small></td><td><small><?= h($l['actor_name'] ?? $l['actor_label']) ?></small></td>
          <td><?php if (in_array($l['kind'], REVERSIBLE_KINDS, true) && !$l['reversed_by'] && (int)$l['user_id'] !== $me['id']): ?>
            <form method="post" action="points.php" class="inline"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="reverse">
              <input type="hidden" name="entry" value="<?= (int)$l['id'] ?>"><input type="hidden" name="user_id" value="<?= (int)$fu ?>">
              <input class="inp sm" name="reason" minlength="5" maxlength="255" required placeholder="reason"><button class="btn sm ghost danger" type="submit">Reverse</button></form>
          <?php elseif ($l['reversed_by']): ?><small>reversed by #<?= (int)$l['reversed_by'] ?></small><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No ledger entries yet.</p><?php endif; ?>
  </div>
</section>

<section class="view g12" id="v-recon" data-title="Reconciliation" data-sub="Checks that every cached balance, refund and reserved stock agrees with the ledger and the requests.">
  <div class="card s4 stack"><h3>Summary</h3>
    <dl class="kv"><dt>Ledger rows</dt><dd><?= (int)$tot['n'] ?></dd><dt>Sum of the ledger</dt><dd><?= (int)$tot['ledger'] ?></dd><dt>Sum of cached balances</dt><dd><?= (int)$tot['cached'] ?></dd>
      <dt>Result</dt><dd class="<?= $problems ? 'recon-bad' : 'recon-ok' ?>"><?= $problems ? $problems . ' problem(s)' : 'Everything reconciles' ?></dd></dl>
    <p class="hint">The same checks run from the command line: <code>php tools/reconcile.php</code></p>
  </div>
  <div class="card s8"><h3>Checks</h3>
    <div class="scroll"><table class="tbl"><thead><tr><th>Check</th><th>Result</th></tr></thead><tbody>
    <?php foreach ($recon as $name => $bad): ?>
      <tr><td><?= h($name) ?></td><td><?= $bad ? '<span class="recon-bad">' . count($bad) . ' problem(s)</span><br><small>' . h(json_encode(array_slice($bad, 0, 5))) . '</small>' : '<span class="recon-ok">OK</span>' ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  </div>
</section>

<?php shell_close(); ?>
