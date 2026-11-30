<?php
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_admin();
redeem_expire_due(50);   /* overdue requests are expired and refunded even if the scheduled job is not set up */

/* READ: numbers on top */
$one = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$nUsers = $one("SELECT COUNT(*) FROM users WHERE role = 'student'" . (dev_mode() ? '' : ' AND is_simulated = 0'));
$nCards = $one("SELECT COUNT(*) FROM cards WHERE role = 'student'" . (dev_mode() ? '' : ' AND is_simulated = 0'));
$nAcc   = $one("SELECT COUNT(*) FROM deposits WHERE status = 'accepted'" . sim_filter('user_id'));
$nPend  = $one("SELECT COUNT(*) FROM redeems WHERE status = 'pending'" . (dev_mode() ? '' : ' AND is_simulated = 0'));
$nAppr  = $one("SELECT COUNT(*) FROM redeems WHERE status = 'approved'" . (dev_mode() ? '' : ' AND is_simulated = 0'));
$nOpen  = $one("SELECT COUNT(*) FROM alerts WHERE status = 'open'" . (dev_mode() ? '' : ' AND is_simulated = 0'));
/* approved before Phase 2, no expiry: an administrator must decide (handed out -> Mark claimed; not handed out -> refund) */
$nLegacy = $one("SELECT COUNT(*) FROM redeems WHERE legacy = 1 AND status = 'approved' AND expires_at IS NULL" . (dev_mode() ? '' : ' AND is_simulated = 0'));

/* READ: progress of every student, best first (ranked by points earned in total) */
$prog = rows($pdo, "SELECT u.id, u.full_name, u.rfid, u.points, u.status,
  COUNT(d.id) total,
  COALESCE(SUM(d.status = 'accepted'), 0) ok,
  COALESCE(SUM(d.status = 'wrong'), 0) wrong,
  COALESCE(SUM(d.status = 'accepted' AND d.actual = 'bio'), 0) bio,
  COALESCE(SUM(d.status = 'accepted' AND d.actual = 'non'), 0) non,
  COALESCE(SUM(d.status = 'accepted' AND d.actual = 'rec'), 0) rec,
  COALESCE(SUM(d.points), 0) earned,
  MAX(d.created_at) last_at,
  (SELECT COUNT(*) FROM redeems r WHERE r.user_id = u.id AND r.status = 'claimed') claimed
  FROM users u LEFT JOIN deposits d ON d.user_id = u.id
  WHERE u.role = 'student'" . (dev_mode() ? '' : ' AND u.is_simulated = 0') . "
  GROUP BY u.id, u.full_name, u.rfid, u.points, u.status
  ORDER BY earned DESC, u.full_name");

/* READ: full-bin reports with the sensor reading at report time AND now (Phase 4). Simulated reports only in development. */
$far = $_GET['ar'] ?? 'open';
$asql = $far === 'all' ? '' : ($far === 'open' ? " AND a.status IN ('open','confirmed')" : (isset(REPORT_STATES[$far]) ? ' AND a.status = ' . $pdo->quote($far) : " AND a.status IN ('open','confirmed')"));
$alerts = rows($pdo, 'SELECT a.*, s.code station_code, u.points u_points, rv.full_name reviewer, m.id comp_id, m.availability, m.availability_at, m.fill_pct, m.sensor_error, m.status comp_status, '
  . fresh_sql() . ' fresh, TIMESTAMPDIFF(SECOND, m.availability_at, NOW()) age
  FROM alerts a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN users rv ON rv.id = a.reviewed_by LEFT JOIN stations s ON s.id = a.station_id
  LEFT JOIN compartments m ON m.station_id = a.station_id AND m.category = a.bin WHERE 1' . (dev_mode() ? '' : ' AND a.is_simulated = 0') . $asql . '
  ORDER BY a.status = \'open\' DESC, a.id DESC LIMIT 150');
$nearReadings = function ($a) use ($pdo) {   /* readings of that compartment from 15 min before to 15 min after the report */
  return $a['comp_id'] ? rows($pdo, 'SELECT fill_pct, status, error, created_at FROM bin_readings WHERE compartment_id = ? AND created_at BETWEEN DATE_SUB(?, INTERVAL 15 MINUTE) AND DATE_ADD(?, INTERVAL 15 MINUTE) ORDER BY id DESC LIMIT 6',
    [(int)$a['comp_id'], $a['created_at'], $a['created_at']]) : [];
};
$penAmt = penalty_amount('false_report');
$fr = $_GET['rs'] ?? 'open';
$rsql = ['open' => " AND r.status IN ('pending','approved')", 'all' => '', 'legacy' => " AND r.legacy = 1 AND r.status = 'approved' AND r.expires_at IS NULL"][$fr] ?? (isset(REDEEM_STATES[$fr]) ? ' AND r.status = ' . $pdo->quote($fr) : '');
$redeems = rows($pdo, "SELECT r.*, u.full_name, (r.expires_at IS NOT NULL AND r.expires_at <= NOW()) due FROM redeems r LEFT JOIN users u ON u.id = r.user_id WHERE 1" . (dev_mode() ? '' : ' AND r.is_simulated = 0') . $rsql . "
  ORDER BY FIELD(r.status, 'pending', 'approved') = 0, FIELD(r.status, 'pending', 'approved'), r.id DESC LIMIT 200");
$students = rows($pdo, "SELECT id, full_name FROM users WHERE role = 'student'" . (dev_mode() ? '' : ' AND is_simulated = 0') . " ORDER BY full_name");

/* READ: monitor deposits (filters come from the URL) */
$fu = (int)($_GET['u'] ?? 0);
$fs = $_GET['s'] ?? '';
$sql = 'SELECT d.*, u.full_name FROM deposits d JOIN users u ON u.id = d.user_id WHERE 1' . sim_filter('d.user_id');
$p = [];
if ($fu) { $sql .= ' AND d.user_id = ?'; $p[] = $fu; }
if (in_array($fs, ['accepted', 'wrong', 'blocked'], true)) { $sql .= ' AND d.status = ?'; $p[] = $fs; }
$deps = rows($pdo, $sql . ' ORDER BY d.id DESC LIMIT 200', $p);

$week = week_series($pdo, null);
$pendList = rows($pdo, "SELECT r.*, u.full_name FROM redeems r JOIN users u ON u.id = r.user_id WHERE r.status = 'pending'" . (dev_mode() ? '' : ' AND r.is_simulated = 0') . ' ORDER BY r.id LIMIT 4');

shell_open([
  'title' => 'Admin dashboard', 'user' => $_SESSION['name'] ?? 'Admin', 'role' => 'admin', 'refresh' => 20,
  'nav' => [
    ['overview', 'Overview', 'home'],
    ['students', 'Students progress', 'chart'],
    ['alerts', 'Bins and alerts', 'bell', $nOpen],
    ['redeems', 'Reward requests', 'gift', $nPend + $nAppr],
    ['monitor', 'Monitor deposits', 'list'],
    ['link', 'Rewards and stock', 'gift', 'rewards.php'],
    ['link', 'Points and penalties', 'trophy', 'points.php'],
    ['link', 'Audit history', 'book', 'audit.php'],
    ['link', 'Manage users', 'users', 'index.php'],
    ['link', 'Cards and codes', 'user', 'codes.php'],
    ['link', 'Stations and devices', 'list', 'stations.php'],
    ...(dev_mode() ? [['link', 'Bin simulator', 'bin', 'bin.php']] : []),
    ['link', 'Camera', 'camera', 'camera.php'],
    ['link', 'Public home', 'leaf', 'index.html'],
  ],
]);

/* reusable pieces */
$redeemTable = function ($list, $withUser = true) {
  ob_start(); ?>
  <div class="scroll"><table class="tbl">
    <thead><tr><th>Reference</th><?= $withUser ? '<th>User</th>' : '' ?><th>Reward</th><th>Points</th><th>Requested</th><th>Status</th><th>Expires</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): $legacyOpen = (int)$r['legacy'] && $r['status'] === 'approved' && $r['expires_at'] === null; ?>
      <tr>
        <td><b><?= h($r['reference']) ?></b><?= $legacyOpen ? '<br>' . pill('Legacy approval: decide manually', 'bad') . '<br><small>approved ' . h(fmt_time($r['approved_at'] ?: $r['decided_at'])) . ' under the old system, which recorded no hand-out. It may already have been given out.</small>' : ((int)$r['legacy'] ? '<br><small>before Phase 2</small>' : '') ?><?= (int)$r['is_simulated'] ? '<br><small>simulated</small>' : '' ?></td>
        <?= $withUser ? '<td>' . h($r['full_name'] ?? 'deleted account') . '</td>' : '' ?><td><?= h($r['reward']) ?></td><td><?= (int)$r['cost'] ?></td><td><?= h(fmt_time($r['created_at'])) ?></td>
        <td><?= red_pill($r['status']) ?><?= $r['close_reason'] !== '' ? '<br><small>' . h($r['close_reason']) . '</small>' : '' ?><?= $r['claimed_at'] ? '<br><small>claimed ' . h(fmt_time($r['claimed_at'])) . '</small>' : '' ?></td>
        <td><?= in_array($r['status'], ['pending', 'approved'], true) ? ($r['expires_at'] ? h(fmt_time($r['expires_at'])) . ((int)$r['due'] ? ' ' . pill('overdue', 'bad') : '') : '<small>no automatic expiry: review</small>') : '' ?></td>
        <td><?php if ($r['status'] === 'pending' && !(int)$r['due']): ?>
          <?= post_btn('admin_action.php', ['act' => 'approve', 'id' => $r['id']], 'Approve') ?>
          <form method="post" action="admin_action.php" class="inline"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="reject"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <input class="inp sm" name="reason" maxlength="200" placeholder="reason (optional)"><button class="btn sm ghost danger" type="submit">Reject</button></form>
        <?php elseif ($r['status'] === 'approved' && !(int)$r['due']): ?>
          <?= post_btn('admin_action.php', ['act' => 'claim', 'id' => $r['id']], 'Mark claimed', 'btn sm', 'Confirm that ' . ($r['full_name'] ?? 'the student') . ' physically received ' . $r['reward'] . ' (' . $r['reference'] . ')?') ?>
          <?php if (!$legacyOpen): ?><?= post_btn('admin_action.php', ['act' => 'cancel', 'id' => $r['id'], 'reason' => 'cancelled by an administrator'], 'Cancel and refund', 'btn sm ghost danger', 'Cancel ' . $r['reference'] . ' and give the points back?') ?>
          <?php else: ?><form method="post" action="admin_action.php" class="inline" onsubmit="return confirm('Refund <?= (int)$r['cost'] ?> points for <?= h($r['reference']) ?>? Only if the reward was NOT handed out.')">
            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="expire"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <input class="inp sm" name="reason" maxlength="200" minlength="5" required placeholder="how was it checked? (required)">
            <label class="hint"><input type="checkbox" name="legacy_not_handed_out" value="1" required> I confirmed it was NOT handed out</label>
            <button class="btn sm ghost danger" type="submit">Close and refund</button></form><?php endif; ?>
        <?php elseif ((int)$r['due'] && in_array($r['status'], ['pending', 'approved'], true)): ?>
          <?= post_btn('admin_action.php', ['act' => 'expire', 'id' => $r['id']], 'Expire now', 'btn sm ghost') ?>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php return ob_get_clean();
};
?>

<!-- OVERVIEW -->
<section class="view g12 v-over" id="v-overview" data-title="Admin dashboard" data-sub="Watch every student, answer alerts and approve rewards. Refreshes every 20 seconds.">
  <?= stat_tile('users', $nUsers . ' / ' . $nCards, 'Students registered') ?>
  <?= stat_tile('check', $nAcc, 'Accepted deposits', 'blue') ?>
  <?= stat_tile('gift', $nPend, 'Pending redeems', $nPend ? 'gold' : '') ?>
  <?= stat_tile('bell', $nOpen, 'Open alerts', $nOpen ? 'red' : '') ?>

  <div class="card s7"><h3>All students this week <small>accepted items per day</small></h3><?= week_chart($week) ?></div>
  <div class="card s5"><h3>Bins <small>live</small></h3><div class="body"><?= bin_lines($pdo, true) ?></div></div>

  <div class="card s4"><h3>Top students <small><button class="btn sm ghost" type="button" onclick="segbinShow('students')">All</button></small></h3>
    <div class="body">
    <?php if ($prog): ?><ul class="list">
      <?php foreach (array_slice($prog, 0, 5) as $i => $s): ?>
      <li><span class="medal <?= $i < 3 ? 'g' . ($i + 1) : '' ?>"><?= $i + 1 ?></span><span class="grow"><?= h($s['full_name']) ?><br><small><?= (int)$s['ok'] ?> sorted right</small></span><em><?= (int)$s['earned'] ?> pts</em></li>
      <?php endforeach; ?></ul>
    <?php else: ?><p class="empty">No students yet.</p><?php endif; ?>
    </div>
  </div>
  <div class="card s4"><h3>Waiting for you <small><button class="btn sm ghost" type="button" onclick="segbinShow('redeems')">All</button></small></h3>
    <div class="body">
    <?php if ($pendList): ?><ul class="list">
      <?php foreach (array_slice($pendList, 0, 4) as $r): ?>
      <li><span class="grow"><?= h($r['full_name']) ?><br><small><?= h($r['reward']) ?> &middot; <?= (int)$r['cost'] ?> pts</small></span>
        <?= post_btn('admin_action.php', ['act' => 'approve', 'id' => $r['id']], 'Approve') ?></li>
      <?php endforeach; ?></ul>
    <?php else: ?><p class="empty">No pending reward requests.</p><?php endif; ?>
    </div>
  </div>
  <div class="card s4"><h3>Latest deposits <small><button class="btn sm ghost" type="button" onclick="segbinShow('monitor')">Monitor</button></small></h3>
    <div class="body">
    <?php if ($deps): ?><ul class="list">
      <?php foreach (array_slice($deps, 0, 6) as $x): ?>
      <li><span class="grow"><?= h($x['full_name']) ?> &middot; <?= h($x['item']) ?><br><small><?= h(fmt_time($x['created_at'])) ?></small></span><?= dep_pill($x['status']) ?></li>
      <?php endforeach; ?></ul>
    <?php else: ?><p class="empty">No deposits yet.</p><?php endif; ?>
    </div>
  </div>
</section>

<!-- STUDENTS PROGRESS -->
<section class="view" id="v-students" data-title="Students progress" data-sub="Ranked by points earned. Students only ever see their own card.">
  <?php if ($prog): ?>
  <div class="pgrid">
    <?php foreach ($prog as $i => $s):
      $nx = next_reward((int)$s['points']);
      $acc = ($s['ok'] + $s['wrong']) ? (int)round($s['ok'] / ($s['ok'] + $s['wrong']) * 100) : 0;   /* a full bin (blocked) is not the student's mistake */ ?>
    <article class="pcard <?= ($i === 0 && $s['earned'] > 0) ? 'top' : '' ?>">
      <header>
        <span class="avatar"><?= h(initials($s['full_name'])) ?></span>
        <div><h3><?= h($s['full_name']) ?></h3><small>RFID <?= h($s['rfid']) ?><?= $s['status'] !== 'active' ? ' &middot; ' . h($s['status']) : '' ?></small></div>
        <span class="rank">#<?= $i + 1 ?></span>
      </header>
      <div class="pc-pts"><b><?= (int)$s['points'] ?></b><span>EcoPoints now</span><em><?= (int)$s['earned'] ?> earned in total</em></div>
      <div><?= catbar(['bio' => $s['bio'], 'non' => $s['non'], 'rec' => $s['rec']]) ?></div>
      <div class="pc-next">
        <div class="lbl"><span><?= $nx ? 'Next: ' . h($nx['name']) : 'All rewards unlocked' ?></span><span><?= $nx ? (int)$nx['need'] . ' to go' : 'Done' ?></span></div>
        <div class="meter"><span style="width:<?= $nx ? $nx['pct'] : 100 ?>%"></span></div>
      </div>
      <div class="pc-foot">
        <div><b><?= (int)$s['total'] ?></b><small>Deposits</small></div>
        <div><b><?= $acc ?>%</b><small>Accuracy</small></div>
        <div><b><?= (int)$s['claimed'] ?></b><small>Rewards claimed</small></div>
      </div>
      <p class="pc-last"><?= $s['last_at'] ? 'Last deposit ' . h(fmt_time($s['last_at'])) : 'No deposits yet' ?></p>
    </article>
    <?php endforeach; ?>
  </div>
  <?php else: ?><div class="card"><p class="empty">No students yet. They appear here after they register.</p></div><?php endif; ?>
</section>

<!-- BINS AND ALERTS -->
<section class="view g12 v-full" id="v-alerts" data-title="Bins and alerts" data-sub="Compartments open only when their ultrasonic sensor reports Available. Student reports never change that: compare them with the readings and decide.">
  <div class="card s12"><h3>Bins <small>sensor status: full at <?= (int)setting_int('fill_full_percent') ?>%, available again below <?= (int)setting_int('fill_release_percent') ?>%, offline after <?= (int)setting_int('availability_max_age_seconds') ?> s without a reading</small></h3><?= bin_lines($pdo, true) ?></div>
  <div class="card s12"><h3>Full-bin reports <small>false-report penalty: <?= $penAmt === null ? 'not configured (Points and penalties > Points settings)' : $penAmt . ' points' . (setting_int('penalty_false_report') === null ? ' (development default)' : '') ?></small></h3>
    <form class="toolbar" method="get" action="admin.php#alerts"><select class="sel" name="ar" onchange="this.form.submit()" aria-label="Filter reports">
      <option value="open" <?= $far === 'open' ? 'selected' : '' ?>>Needs action (pending + confirmed)</option><option value="all" <?= $far === 'all' ? 'selected' : '' ?>>All reports</option>
      <?php foreach (REPORT_STATES as $k => [$l]): ?><option value="<?= h($k) ?>" <?= $far === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></form>
    <?php if ($alerts): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Report</th><th>Student</th><th>Compartment</th><th>Sensor at report</th><th>Sensor now</th><th>Status</th><th>Decision</th></tr></thead>
      <tbody>
      <?php foreach ($alerts as $a): $now = $a['comp_id'] ? comp_status(['status' => $a['comp_status']] + $a) : null; $near = in_array($a['status'], ['open', 'confirmed', 'dismissed'], true) ? $nearReadings($a) : []; ?>
        <tr>
          <td><b><?= h($a['reference']) ?></b><br><small><?= h(fmt_time($a['created_at'])) ?></small><?= (int)$a['is_simulated'] ? '<br><small>simulated</small>' : '' ?></td>
          <td><?= h($a['user_name']) ?><?= $a['u_points'] !== null ? '<br><small>' . (int)$a['u_points'] . ' pts available</small>' : '' ?></td>
          <td><?= h(CATS[$a['bin']]['name'] ?? $a['bin']) ?><br><small><?= $a['station_code'] ? h($a['station_code']) : 'no station' ?></small></td>
          <td><?= $a['sensor_status'] ? comp_pill($a['sensor_status']) . ($a['sensor_fill_pct'] !== null ? ' ' . (int)$a['sensor_fill_pct'] . '%' : '') . ($a['sensor_reading_at'] ? '<br><small>read ' . h(fmt_time($a['sensor_reading_at'])) . '</small>' : '') : '<small>no reading</small>' ?>
            <?php if ($near): ?><br><small>around then: <?= implode(', ', array_map(fn($x) => h(date('g:i', strtotime($x['created_at']))) . ' ' . ($x['fill_pct'] !== null ? (int)$x['fill_pct'] . '%' : h($x['error'] ?: $x['status'])), $near)) ?></small><?php endif; ?></td>
          <td><?= $now ? comp_pill($now) . '<br><small>' . h(reading_text($a)) . '</small>' : '<small>-</small>' ?></td>
          <td><?= report_pill($a['status']) ?><?= $a['review_note'] !== '' ? '<br><small>' . h($a['review_note']) . '</small>' : '' ?><?= $a['reviewer'] ? '<br><small>by ' . h($a['reviewer']) . ', ' . h(fmt_time($a['reviewed_at'])) . '</small>' : '' ?>
            <?= $a['evidence'] !== '' ? '<br><small>evidence: ' . h($a['evidence']) . '</small>' : '' ?><?= $a['penalty_ledger_id'] ? '<br><small>penalty: ledger #' . (int)$a['penalty_ledger_id'] . '</small>' : '' ?></td>
          <td><?php if ($a['status'] === 'open'): ?><?= post_btn('admin_action.php', ['act' => 'report', 'decision' => 'confirm', 'id' => $a['id']], 'Confirm full') ?><?php endif; ?>
            <?php if (in_array($a['status'], ['open', 'confirmed'], true)): ?><?= post_btn('admin_action.php', ['act' => 'report', 'decision' => 'resolve', 'id' => $a['id'], 'note' => 'bin emptied'], 'Resolved: emptied', 'btn sm ghost') ?>
            <details><summary class="hint">Dismiss</summary><form method="post" action="admin_action.php" class="stack">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="report"><input type="hidden" name="decision" value="dismiss"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
              <select class="sel" name="reason_code" required><?php foreach (DISMISS_REASONS as $k => $l): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?></select>
              <input class="inp sm" name="note" maxlength="200" placeholder="note (optional)"><button class="btn sm ghost" type="submit">Dismiss, no deduction</button></form></details><?php endif; ?>
            <?php if (in_array($a['status'], ['open', 'dismissed'], true)): ?>
              <?php if ($a['sensor_status'] === 'available'): ?>
            <details><summary class="hint">Deliberate false report&hellip;</summary><form method="post" action="admin_action.php" class="stack" onsubmit="return confirm('Deduct <?= (int)$penAmt ?> points (at most the available balance) from <?= h(addslashes($a['user_name'])) ?> for <?= h($a['reference']) ?>?')">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="report"><input type="hidden" name="decision" value="false_report"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
              <input class="inp sm" name="evidence" minlength="10" maxlength="500" required placeholder="supporting evidence: what you saw at the bin, when (required)">
              <input class="inp sm" name="note" minlength="5" maxlength="200" required placeholder="documented reason (required, shown to the student)">
              <label class="hint"><input type="checkbox" name="checked" value="1" required> I checked the bin in person; it was not full</label>
              <label class="hint"><input type="checkbox" name="confirmed" value="1" required> The report was deliberately false, not an honest mistake</label>
              <button class="btn sm ghost danger" type="submit"<?= $penAmt === null ? ' disabled' : '' ?>>Confirm false report<?= $penAmt !== null ? ' (&minus;' . (int)$penAmt . ')' : '' ?></button></form></details>
              <?php else: ?><small>No penalty possible: the sensor showed <?= $a['sensor_status'] ? h(BIN_STATUS[$a['sensor_status']][0]) : 'no reading' ?> at report time.</small><?php endif; ?>
            <?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No reports here.</p><?php endif; ?>
    <p class="hint">Confirm: the report was right (no deduction). Dismiss: wrong but honest, a sensor fault, or not enough evidence (never a deduction). Deliberate false report: only after checking the bin in person, with evidence and a reason; it uses the Phase 2 penalty (capped at the balance, once per report) and is audited.</p>
  </div>
</section>

<!-- REDEEMS -->
<section class="view v-full" id="v-redeems" data-title="Reward requests" data-sub="Pending: approve or reject. Approved: mark claimed when the student receives the item. Rejected, cancelled and expired requests return the points once.">
  <?php if ($nLegacy): ?><div class="card"><h3>Legacy approvals need a decision <small><?= pill($nLegacy . ' to resolve', 'bad') ?></small></h3><div class="body">
    <p>These requests were approved before Phase 2. The old system took the points but recorded no hand-out, so the reward <b>may already have been given out</b>. They never expire on their own and are never refunded automatically.</p>
    <p><b>Handed out</b> (or you cannot rule it out): <i>Mark claimed</i>. <b>Not handed out</b> (checked with the booth record or the student): tick the confirmation, write how you checked, then <i>Close and refund</i>. Both are audited.</p>
    <p><a class="btn sm" href="admin.php?rs=legacy#redeems">Show only legacy approvals</a></p></div></div><?php endif; ?>
  <div class="card"><h3>Requests <small><?= $nPend ?> pending, <?= $nAppr ?> waiting to be claimed<?= $nLegacy ? ', ' . $nLegacy . ' legacy approval(s) to resolve' : '' ?></small></h3>
    <form class="toolbar" method="get" action="admin.php#redeems">
      <select class="sel" name="rs" onchange="this.form.submit()" aria-label="Filter by status">
        <?php foreach (['open' => 'Open (pending and approved)', 'legacy' => 'Legacy approvals (need a decision)', 'all' => 'All'] + array_map(fn($x) => $x[0], array_diff_key(REDEEM_STATES, ['declined' => 1])) as $k => $v): ?>
        <option value="<?= h($k) ?>" <?= $fr === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
      </select>
      <?= post_btn('admin_action.php', ['act' => 'expire_due'], 'Process expired requests now', 'btn sm ghost') ?>
      <span class="hint">Pending requests expire after <?= (int)setting_int('redeem_pending_days') ?> days; approved ones <?= (int)setting_int('redeem_claim_days') ?> days after approval.</span>
    </form>
    <?= $redeems ? $redeemTable($redeems) : '<p class="empty">No requests match.</p>' ?>
  </div>
</section>

<!-- MONITOR -->
<section class="view v-full" id="v-monitor" data-title="Monitor deposits" data-sub="Every input made at the bin, newest first.">
  <div class="card"><h3>Deposits <small><?= count($deps) ?> shown</small></h3>
    <form class="toolbar" method="get" action="admin.php#monitor">
      <select class="sel" name="u" aria-label="Filter by user" onchange="this.form.submit()">
        <option value="0">All users</option>
        <?php foreach ($students as $s): ?><option value="<?= (int)$s['id'] ?>" <?= $fu === (int)$s['id'] ? 'selected' : '' ?>><?= h($s['full_name']) ?></option><?php endforeach; ?>
      </select>
      <select class="sel" name="s" aria-label="Filter by result" onchange="this.form.submit()">
        <option value="">All results</option>
        <?php foreach (['accepted' => 'Accepted', 'wrong' => 'Wrong bin', 'blocked' => 'Bin full'] as $k => $v): ?>
        <option value="<?= $k ?>" <?= $fs === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
      </select>
    </form>
    <?php if ($deps): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Time</th><th>User</th><th>Item at camera</th><th>Bin chosen</th><th>Result</th><th>Points</th></tr></thead>
      <tbody>
      <?php foreach ($deps as $x): ?>
        <tr>
          <td><?= h(fmt_time($x['created_at'])) ?></td><td><?= h($x['full_name']) ?></td><td><?= h($x['item']) ?></td>
          <td><?= h(CATS[$x['chosen']]['name'] ?? $x['chosen']) ?></td><td><?= dep_pill($x['status']) ?></td><td><?= $x['points'] ? '+' . (int)$x['points'] : '0' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No deposits match.</p><?php endif; ?>
  </div>
</section>

<?php shell_close(); ?>
