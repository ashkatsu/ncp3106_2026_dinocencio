<?php
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_admin();

/* READ: numbers on top */
$one = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$nUsers = $one("SELECT COUNT(*) FROM users WHERE role = 'student'" . (dev_mode() ? '' : ' AND is_simulated = 0'));
$nCards = $one("SELECT COUNT(*) FROM cards WHERE role = 'student'" . (dev_mode() ? '' : ' AND is_simulated = 0'));
$nAcc   = $one("SELECT COUNT(*) FROM deposits WHERE status = 'accepted'" . sim_filter('user_id'));
$nPend  = $one("SELECT COUNT(*) FROM redeems WHERE status = 'pending'");
$nOpen  = $one("SELECT COUNT(*) FROM alerts WHERE status = 'open'");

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
  (SELECT COUNT(*) FROM redeems r WHERE r.user_id = u.id AND r.status = 'approved') claimed
  FROM users u LEFT JOIN deposits d ON d.user_id = u.id
  WHERE u.role = 'student'" . (dev_mode() ? '' : ' AND u.is_simulated = 0') . "
  GROUP BY u.id, u.full_name, u.rfid, u.points, u.status
  ORDER BY earned DESC, u.full_name");

$alerts  = rows($pdo, 'SELECT * FROM alerts ORDER BY id DESC LIMIT 100');
$redeems = rows($pdo, "SELECT r.*, u.full_name FROM redeems r JOIN users u ON u.id = r.user_id WHERE 1" . (dev_mode() ? '' : ' AND u.is_simulated = 0') . " ORDER BY (r.status = 'pending') DESC, r.id DESC LIMIT 100");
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
$pendList = array_values(array_filter($redeems, fn($r) => $r['status'] === 'pending'));

shell_open([
  'title' => 'Admin dashboard', 'user' => $_SESSION['name'] ?? 'Admin', 'role' => 'admin', 'refresh' => 20,
  'nav' => [
    ['overview', 'Overview', 'home'],
    ['students', 'Students progress', 'chart'],
    ['alerts', 'Bins and alerts', 'bell', $nOpen],
    ['redeems', 'Reward requests', 'gift', $nPend],
    ['monitor', 'Monitor deposits', 'list'],
    ['link', 'Manage users', 'users', 'index.php'],
    ['link', 'Cards and codes', 'user', 'codes.php'],
    ...(dev_mode() ? [['link', 'Bin simulator', 'bin', 'bin.php']] : []),
    ['link', 'Camera', 'camera', 'camera.php'],
    ['link', 'Public home', 'leaf', 'index.html'],
  ],
]);

/* reusable pieces */
$redeemTable = function ($list, $withUser = true) {
  ob_start(); ?>
  <div class="scroll"><table class="tbl">
    <thead><tr><?= $withUser ? '<th>User</th>' : '' ?><th>Reward</th><th>Points</th><th>Requested</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): ?>
      <tr>
        <?= $withUser ? '<td>' . h($r['full_name']) . '</td>' : '' ?><td><?= h($r['reward']) ?></td><td><?= (int)$r['cost'] ?></td><td><?= h(fmt_time($r['created_at'])) ?></td><td><?= red_pill($r['status']) ?></td>
        <td><?php if ($r['status'] === 'pending'): ?>
          <?= post_btn('admin_action.php', ['act' => 'approve', 'id' => $r['id']], 'Approve') ?>
          <?= post_btn('admin_action.php', ['act' => 'decline', 'id' => $r['id']], 'Decline', 'btn sm ghost danger') ?>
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
<section class="view g12 v-full" id="v-alerts" data-title="Bins and alerts" data-sub="A reported bin is blocked at the bin. Press Done emptying after you clear it.">
  <div class="card s5"><h3>Bins</h3><?= bin_lines($pdo, true) ?></div>
  <div class="card s7"><h3>Alert log</h3>
    <?php if ($alerts): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Bin</th><th>Reported by</th><th>Time</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($alerts as $a): ?>
        <tr>
          <td><?= h(CATS[$a['bin']]['name'] ?? $a['bin']) ?></td><td><?= h($a['user_name']) ?></td><td><?= h(fmt_time($a['created_at'])) ?></td><td><?= alert_pill($a['status']) ?></td>
          <td><?= $a['status'] === 'open' ? post_btn('admin_action.php', ['act' => 'empty', 'bin' => $a['bin']], 'Done emptying') : ($a['emptied_at'] ? '<small>Emptied ' . h(fmt_time($a['emptied_at'])) . '</small>' : '') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No alerts. All bins are fine.</p><?php endif; ?>
  </div>
</section>

<!-- REDEEMS -->
<section class="view v-full" id="v-redeems" data-title="Reward requests" data-sub="Approve when the user can claim the reward. Declining returns the points.">
  <div class="card"><h3>Requests <small><?= $nPend ?> pending</small></h3>
    <?= $redeems ? $redeemTable($redeems) : '<p class="empty">No redeem requests.</p>' ?>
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
