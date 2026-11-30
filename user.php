<?php
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_student();

$me = rows($pdo, 'SELECT * FROM users WHERE id = ?', [$_SESSION['uid']])[0] ?? null;
if (!$me || $me['status'] !== 'active') { session_destroy(); header('Location: login.html'); exit; }
$uid = (int)$me['id'];
$pts = (int)$me['points'];

$myRed = rows($pdo, 'SELECT * FROM redeems WHERE user_id = ? ORDER BY id DESC', [$uid]);
$myAl  = rows($pdo, 'SELECT * FROM alerts WHERE user_id = ? ORDER BY id DESC', [$uid]);
$myDep = rows($pdo, 'SELECT * FROM deposits WHERE user_id = ? ORDER BY id DESC LIMIT 100', [$uid]);
$agg = rows($pdo, "SELECT COUNT(*) total, COALESCE(SUM(status = 'accepted'), 0) ok, COALESCE(SUM(status = 'wrong'), 0) wrong, COALESCE(SUM(points), 0) earned,
  COALESCE(SUM(status = 'accepted' AND actual = 'bio'), 0) bio,
  COALESCE(SUM(status = 'accepted' AND actual = 'non'), 0) non,
  COALESCE(SUM(status = 'accepted' AND actual = 'rec'), 0) rec
  FROM deposits WHERE user_id = ?", [$uid])[0];
$acc = ($agg['ok'] + $agg['wrong']) ? (int)round($agg['ok'] / ($agg['ok'] + $agg['wrong']) * 100) : 0;   /* a full bin (blocked) is not the student's mistake */
$nx = next_reward($pts);
$pend = count(array_filter($myRed, fn($r) => $r['status'] === 'pending'));
$openMine = count(array_filter($myAl, fn($a) => $a['status'] === 'open'));
$week = week_series($pdo, $uid);
$first = explode(' ', trim($me['full_name']))[0];

shell_open([
  'title' => 'My EcoPoints', 'user' => $me['full_name'], 'role' => 'student',
  'nav' => [
    ['overview', 'Overview', 'home'],
    ['rewards', 'Rewards', 'gift', $pend],
    ['alerts', 'Alert the admin', 'bell', $openMine],
    ['history', 'My deposits', 'list'],
    ['guide', 'Item guide', 'book'],
    ['account', 'Account', 'user'],
    ['link', 'Public home', 'leaf', 'index.html'],
  ],
]);
?>

<!-- OVERVIEW -->
<section class="view g12 v-over" id="v-overview" data-title="Hi, <?= h($first) ?>" data-sub="Your own progress. Only you and the admin can see it.">
  <?= stat_tile('check', (int)$agg['ok'], 'Items sorted right') ?>
  <?= stat_tile('chart', $acc . '%', 'Sorting accuracy', 'blue') ?>
  <?= stat_tile('trophy', (int)$agg['earned'], 'Points earned in total', 'gold') ?>
  <?= stat_tile('gift', $pend, 'Reward requests pending', $pend ? 'red' : '') ?>

  <div class="card hero s5">
    <div class="row">
      <div>
        <h2>You have <?= $pts ?> EcoPoints</h2>
        <p><?= $nx ? 'Next reward: ' . h($nx['name']) . '. ' . (int)$nx['need'] . ' more points to go.' : 'Every reward is unlocked. Nice sorting!' ?></p>
                <div class="cta"><button class="btn light sm" type="button" onclick="segbinShow('rewards')">Redeem a reward</button></div>
      </div>
      <div class="ringbox"><div class="ring" style="--p:<?= $nx ? $nx['pct'] : 100 ?>"><div><b><?= $nx ? $nx['pct'] . '%' : '100%' ?></b><small>to next reward</small></div></div></div>
    </div>
  </div>
  <div class="card s7"><h3>Your week <small>accepted items per day</small></h3><?= week_chart($week) ?></div>

  <div class="card s4"><h3>What you sorted</h3><?= cat_donut(['bio' => $agg['bio'], 'non' => $agg['non'], 'rec' => $agg['rec']]) ?></div>
  <div class="card s4"><h3>Bins right now <small>live</small></h3><div class="body"><?= bin_lines($pdo, false) ?></div></div>
  <div class="card s4"><h3>Latest deposits <small><button class="btn sm ghost" type="button" onclick="segbinShow('history')">See all</button></small></h3>
    <div class="body">
    <?php if ($myDep): ?><ul class="list">
      <?php foreach (array_slice($myDep, 0, 6) as $x): ?>
      <li><span class="grow"><?= h($x['item']) ?><br><small><?= h(fmt_time($x['created_at'])) ?></small></span><?= dep_pill($x['status']) ?><em><?= $x['points'] ? '+' . (int)$x['points'] : '0' ?></em></li>
      <?php endforeach; ?></ul>
    <?php else: ?><p class="empty">No deposits yet. Tap your ID at the bin and drop something in.</p><?php endif; ?>
    </div>
  </div>
</section>

<!-- REWARDS -->
<section class="view v-guide" id="v-guide" data-title="Item guide" data-sub="What the camera recognises and which bin each item goes in.">
<div id="guide" style="display:contents">
<div class="card demo">
  <h3>What the camera does</h3>
  <svg viewBox="0 0 300 250" aria-hidden="true">
    <rect x="60" y="8" width="180" height="40" rx="12" fill="#f1f7ec" stroke="#d9e4d2"/>
    <text id="dItem" x="150" y="34" text-anchor="middle" font-family="Inter,sans-serif" font-weight="700" font-size="15" fill="#10231a" opacity="0">brand</text>
    <circle cx="150" cy="78" r="18" fill="#10231a"/><circle id="dEye" cx="150" cy="78" r="10" fill="#4fc27c"/><circle cx="154" cy="74" r="3" fill="#fff"/>
    <g id="dScan" opacity="0"><rect x="60" y="76" width="180" height="4" rx="2" fill="#4fc27c" opacity=".8"/></g>
    <g id="dDropG"><circle id="dDrop" cx="150" cy="120" r="9" fill="#7fd256" opacity="0"/></g>
    <path id="dBody" d="M80 150 H220 L208 240 Q207 246 200 246 H100 Q93 246 92 240 Z" fill="#5f9a3a"/>
    <g id="dLid" style="transform-origin:80px 148px;transform-box:view-box"><rect id="dLidR" x="72" y="138" width="156" height="14" rx="6" fill="#7fd256"/></g>
    <circle cx="150" cy="200" r="16" fill="#fff" opacity=".9"/><path d="M143 200 l5 5 l9 -10" stroke="#1E8A4C" stroke-width="3.5" fill="none" stroke-linecap="round"/>
    <text id="dPts" x="150" y="128" text-anchor="middle" font-family="Inter,sans-serif" font-weight="800" font-size="20" opacity="0"></text>
  </svg>
  <div class="lbl">Tap an item</div>
  <div class="msg">Pick any item on the right to watch the bin scan it and open the right lid.</div>
  <p class="hint">Show the item to the camera. When it is recognised, the right bin opens by itself and your points go up.</p>
</div>
<div class="card gl">
  <h3>Items the camera recognises</h3>
  <div class="bar">
    <input type="search" placeholder="Search an item or brand" aria-label="Search items">
    <button type="button" class="fl on" data-f="all">All</button>
    <button type="button" class="fl" data-f="bio">Biodegradable</button>
    <button type="button" class="fl" data-f="non">Non-biodegradable</button>
    <button type="button" class="fl" data-f="rec">Recyclable</button>
    <span class="count"></span>
  </div>
  <div class="list"></div>
</div>
</div>
</section>

<section class="view v-rows" id="v-rewards" data-title="Rewards" data-sub="Points are held when you request a reward. Claim it at your school booth or barangay hall once approved.">
  <div class="rgrid">
    <?php foreach (REWARDS as $rid => $r): $can = $pts >= $r['cost']; $pct = min($pts / $r['cost'], 1) * 100; ?>
    <article class="card reward <?= $can ? 'ready' : '' ?>">
      <header><h3><?= h($r['name']) ?></h3><span class="cost"><?= (int)$r['cost'] ?> pts</span></header>
      <p><?= h($r['desc']) ?></p>
      <div class="meter"><span style="width:<?= round($pct) ?>%"></span></div>
      <div class="status"><?= $can ? 'You have enough points' : ($r['cost'] - $pts) . ' more points to go' ?></div>
      <?= post_btn('user_action.php', ['act' => 'redeem', 'reward' => $rid], 'Redeem', 'btn sm', '', !$can) ?>
    </article>
    <?php endforeach; ?>
  </div>
  <div class="card"><h3>Your requests</h3>
    <?php if ($myRed): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Reward</th><th>Points</th><th>Requested</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($myRed as $r): ?>
        <tr>
          <td><?= h($r['reward']) ?></td><td><?= (int)$r['cost'] ?></td><td><?= h(fmt_time($r['created_at'])) ?></td>
          <td><?= red_pill($r['status']) ?><?= $r['status'] === 'approved' ? ' <small>Claim it at the school booth or barangay hall.</small>' : '' ?></td>
          <td><?= $r['status'] === 'pending' ? post_btn('user_action.php', ['act' => 'cancel_redeem', 'id' => $r['id']], 'Cancel request', 'btn sm ghost danger') : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No redeem requests yet.</p><?php endif; ?>
  </div>
</section>

<!-- ALERTS -->
<section class="view g12 v-full" id="v-alerts" data-title="Alert the admin" data-sub="Bin already full? Tell the admin. A full bin blocks new deposits for that category until it is emptied.">
  <div class="card s5"><h3>Report a full bin</h3>
    <?= bin_lines($pdo, false) ?>
    <form class="toolbar" method="post" action="user_action.php" style="margin-top:16px">
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input type="hidden" name="act" value="send_alert">
      <select class="sel" name="bin" aria-label="Which bin is full">
        <?php foreach (CATS as $k => $c): ?><option value="<?= h($k) ?>"><?= h($c['name']) ?></option><?php endforeach; ?>
      </select>
      <button class="btn sm" type="submit">Report bin full</button>
    </form>
  </div>
  <div class="card s7"><h3>Your alerts</h3>
    <?php if ($myAl): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Bin</th><th>Sent</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($myAl as $a): ?>
        <tr>
          <td><?= h(CATS[$a['bin']]['name'] ?? $a['bin']) ?></td><td><?= h(fmt_time($a['created_at'])) ?></td><td><?= alert_pill($a['status']) ?></td>
          <td><?= $a['status'] === 'open' ? post_btn('user_action.php', ['act' => 'cancel_alert', 'id' => $a['id']], 'Cancel alert', 'btn sm ghost danger') : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">You have not sent any alerts.</p><?php endif; ?>
  </div>
</section>

<!-- HISTORY -->
<section class="view v-full" id="v-history" data-title="My deposits" data-sub="Everything you dropped in, and whether it earned points.">
  <div class="card"><h3>Deposit history <small><?= count($myDep) ?> shown</small></h3>
    <?php if ($myDep): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Time</th><th>Item</th><th>Bin you chose</th><th>Result</th><th>Points</th></tr></thead>
      <tbody>
      <?php foreach ($myDep as $x): ?>
        <tr>
          <td><?= h(fmt_time($x['created_at'])) ?></td><td><?= h($x['item']) ?></td><td><?= h(CATS[$x['chosen']]['name'] ?? $x['chosen']) ?></td>
          <td><?= dep_pill($x['status']) ?></td><td><?= $x['points'] ? '+' . (int)$x['points'] : '0' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No deposits yet. Tap your ID at the bin and drop something in.</p><?php endif; ?>
  </div>
</section>

<!-- ACCOUNT -->
<section class="view g12" id="v-account" data-title="Account" data-sub="Your details and account settings.">
  <div class="card s6" style="align-self:start"><h3>Your details</h3>
    <dl class="kv">
      <dt>Name</dt><dd><?= h($me['full_name']) ?></dd>
      <dt>Email</dt><dd><?= h($me['email']) ?></dd>
      <dt>RFID</dt><dd class="id"><?= h($me['rfid']) ?></dd>
      <dt>EcoPoints</dt><dd><?= $pts ?></dd>
    </dl>
  </div>
  <div class="card s6" style="align-self:start"><h3>Delete account</h3>
    <p class="sub" style="margin:0 0 14px">This removes your points, deposits and requests. Your card can be registered again afterwards.</p>
    <?= post_btn('user_action.php', ['act' => 'delete_account'], 'Delete my account', 'btn danger', 'Delete your account? Your points, deposits and requests will be removed.') ?>
  </div>
</section>

<?php shell_close(['<script src="catalog.js"></script>', '<script src="guide.js"></script>']); ?>
