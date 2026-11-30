<?php
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_student();

$me = rows($pdo, 'SELECT * FROM users WHERE id = ?', [$_SESSION['uid']])[0] ?? null;
if (!$me || $me['status'] !== 'active') { session_destroy(); header('Location: login.html'); exit; }
$uid = (int)$me['id'];
if (redeem_expire_due(25)) $me = rows($pdo, 'SELECT * FROM users WHERE id = ?', [$uid])[0];   /* overdue requests are closed and refunded */
$bal = balances($pdo, $uid);
$pts = $bal['available'];
$catalog = catalog_for($pdo, $me);
$myLed = rows($pdo, 'SELECT * FROM points_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 200', [$uid]);
$myPen = array_values(array_filter($myLed, fn($l) => $l['kind'] === 'penalty'));
$revOf = []; foreach ($myLed as $l) if ($l['reverses_id']) $revOf[(int)$l['reverses_id']] = (int)$l['id'];

$myRed = rows($pdo, 'SELECT * FROM redeems WHERE user_id = ? ORDER BY id DESC', [$uid]);
$myAl  = rows($pdo, 'SELECT a.*, s.code station_code FROM alerts a LEFT JOIN stations s ON s.id = a.station_id WHERE a.user_id = ? ORDER BY a.id DESC', [$uid]);
$repSt = report_stations($pdo, $me);
$myDep = rows($pdo, 'SELECT * FROM deposits WHERE user_id = ? ORDER BY id DESC LIMIT 100', [$uid]);
$agg = rows($pdo, "SELECT COUNT(*) total, COALESCE(SUM(status = 'accepted'), 0) ok, COALESCE(SUM(status = 'wrong'), 0) wrong, COALESCE(SUM(points), 0) earned,
  COALESCE(SUM(status = 'accepted' AND actual = 'bio'), 0) bio,
  COALESCE(SUM(status = 'accepted' AND actual = 'non'), 0) non,
  COALESCE(SUM(status = 'accepted' AND actual = 'rec'), 0) rec
  FROM deposits WHERE user_id = ?", [$uid])[0];
$acc = ($agg['ok'] + $agg['wrong']) ? (int)round($agg['ok'] / ($agg['ok'] + $agg['wrong']) * 100) : 0;   /* a full bin (blocked) is not the student's mistake */
$nx = next_reward($pts);
$pend = count(array_filter($myRed, fn($r) => in_array($r['status'], ['pending', 'approved'], true)));
$openMine = count(array_filter($myAl, fn($a) => $a['status'] === 'open'));
$week = week_series($pdo, $uid);
$first = explode(' ', trim($me['full_name']))[0];

shell_open([
  'title' => 'My EcoPoints', 'user' => $me['full_name'], 'role' => 'student',
  'nav' => [
    ['overview', 'Overview', 'home'],
    ['rewards', 'Rewards', 'gift', $pend],
    ['alerts', 'Alert the admin', 'bell', $openMine],
    ['points', 'Points history', 'trophy'],
    ['history', 'My deposits', 'list'],
    ['guide', 'Item guide', 'book'],
    ['account', 'Account', 'user'],
    ['link', 'Public home', 'leaf', 'index.html'],
  ],
]);
?>

<!-- OVERVIEW -->
<section class="view g12 v-over" id="v-overview" data-title="Hi, <?= h($first) ?>" data-sub="Your own progress. Only you and the admin can see it.">
  <?= stat_tile('trophy', $pts, 'Available EcoPoints', 'gold') ?>
  <?= stat_tile('gift', $bal['reserved'], 'Reserved for reward requests', $bal['reserved'] ? 'red' : '') ?>
  <?= stat_tile('chart', $bal['earned'], 'Lifetime points earned', 'blue') ?>
  <?= stat_tile('check', (int)$agg['ok'] . ' / ' . $acc . '%', 'Items sorted right / accuracy') ?>

  <div class="card hero s5">
    <div class="row">
      <div>
        <h2>You have <?= $pts ?> EcoPoints</h2>
        <p><?= $bal['reserved'] ? (int)$bal['reserved'] . ' more are reserved for your reward requests. ' : '' ?><?= $nx ? 'Next reward: ' . h($nx['name']) . '. ' . (int)$nx['need'] . ' more points to go.' : 'Every reward is within reach. Nice sorting!' ?></p>
                <div class="cta"><button class="btn light sm" type="button" onclick="segbinShow('rewards')">Redeem a reward</button></div>
      </div>
      <div class="ringbox"><div class="ring" style="--p:<?= $nx ? $nx['pct'] : 100 ?>"><div><b><?= $nx ? $nx['pct'] . '%' : '100%' ?></b><small>to next reward</small></div></div></div>
    </div>
  </div>
  <div class="card s7"><h3>Your week <small>accepted items per day</small></h3><?= week_chart($week) ?></div>

  <div class="card s4"><h3>What you sorted</h3><?= cat_donut(['bio' => $agg['bio'], 'non' => $agg['non'], 'rec' => $agg['rec']]) ?></div>
  <div class="card s4"><h3>Bins right now <small>live</small></h3><div class="body"><?= bin_lines($pdo, false, (int)$me['is_simulated']) ?></div></div>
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

<section class="view v-rows" id="v-rewards" data-title="Rewards" data-sub="Requesting a reward reserves its points and one item. Claim it at your school booth or barangay hall once approved. Quote the reference.">
  <div class="rgrid">
    <?php foreach ($catalog as $r): $cost = (int)$r['cost']; $stock = (int)$r['stock']; $can = $pts >= $cost && $stock > 0; $pct = min($pts / max(1, $cost), 1) * 100; ?>
    <article class="card reward <?= $can ? 'ready' : '' ?>">
      <header><h3><?= h($r['name']) ?></h3><span class="cost"><?= $cost ?> pts</span></header>
      <p><?= h($r['description']) ?></p>
      <div class="meter"><span style="width:<?= round($pct) ?>%"></span></div>
      <div class="status"><?= $stock > 0 ? $stock . ' in stock' : 'Out of stock' ?> &middot; <?= $pts >= $cost ? 'You have enough points' : ($cost - $pts) . ' more points to go' ?></div>
      <?= post_btn('user_action.php', ['act' => 'redeem', 'reward' => $r['code'], 'rk' => request_key()], 'Redeem', 'btn sm', '', !$can) ?>
    </article>
    <?php endforeach; if (!$catalog): ?><div class="card"><p class="empty">No rewards are available right now.</p></div><?php endif; ?>
  </div>
  <div class="card"><h3>Your requests <small><?= (int)$bal['reserved'] ?> points reserved</small></h3>
    <?php if ($myRed): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Reference</th><th>Reward</th><th>Points</th><th>Requested</th><th>Status</th><th>Until</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($myRed as $r): $open = in_array($r['status'], ['pending', 'approved'], true); ?>
        <tr>
          <td><b><?= h($r['reference']) ?></b></td><td><?= h($r['reward']) ?></td><td><?= (int)$r['cost'] ?></td><td><?= h(fmt_time($r['created_at'])) ?></td>
          <td><?= red_pill($r['status']) ?><?= $r['status'] === 'approved' ? ' <small>Claim it at the school booth or barangay hall.</small>' : '' ?>
            <?= $r['refunded_at'] ? '<br><small>' . (int)$r['cost'] . ' points returned' . ($r['close_reason'] !== '' ? ': ' . h($r['close_reason']) : '') . '</small>' : '' ?>
            <?= $r['claimed_at'] ? '<br><small>claimed ' . h(fmt_time($r['claimed_at'])) . '</small>' : '' ?></td>
          <td><?= $open && $r['expires_at'] ? h(fmt_time($r['expires_at'])) : '' ?></td>
          <td><?= $r['status'] === 'pending' ? post_btn('user_action.php', ['act' => 'cancel_redeem', 'id' => $r['id']], 'Cancel request', 'btn sm ghost danger') : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No redeem requests yet.</p><?php endif; ?>
  </div>
</section>

<!-- POINTS HISTORY -->
<section class="view g12 v-full" id="v-points" data-title="Points history" data-sub="Every change to your EcoPoints, with the reason. Nothing here can be edited.">
  <div class="card s12"><h3>Your balance</h3>
    <dl class="kv"><dt>Available</dt><dd><?= $pts ?></dd><dt>Reserved for requests</dt><dd><?= (int)$bal['reserved'] ?></dd><dt>Lifetime earned</dt><dd><?= (int)$bal['earned'] ?></dd>
      <dt>Redeemed (claimed rewards)</dt><dd><?= (int)$bal['redeemed'] ?></dd><dt>Penalties</dt><dd><?= (int)$bal['penalties'] ?></dd></dl>
  </div>
  <div class="card s8"><h3>Transactions</h3>
    <?php if ($myLed): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Time</th><th>Type</th><th>Change</th><th>Balance</th><th>Details</th></tr></thead>
      <tbody>
      <?php foreach ($myLed as $l): ?>
        <tr><td><?= h(fmt_time($l['created_at'])) ?></td><td><?= h(LEDGER_KINDS[$l['kind']] ?? $l['kind']) ?></td>
          <td class="<?= $l['delta'] >= 0 ? 'pos' : 'neg' ?>"><?= ($l['delta'] > 0 ? '+' : '') . (int)$l['delta'] ?></td><td><?= (int)$l['balance_after'] ?></td>
          <td><small><?= h($l['reason']) ?><?= isset($revOf[(int)$l['id']]) ? ' (reversed)' : '' ?></small></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">No transactions yet.</p><?php endif; ?>
  </div>
  <div class="card s4"><h3>Penalties</h3>
    <?php if ($myPen): ?><ul class="list">
      <?php foreach ($myPen as $l): ?>
      <li><span class="grow"><?= h($l['reason']) ?><br><small><?= h(fmt_time($l['created_at'])) ?> &middot; requested <?= (int)$l['requested'] ?>, deducted <?= -(int)$l['delta'] ?><?= isset($revOf[(int)$l['id']]) ? ' &middot; reversed' : '' ?></small></span></li>
      <?php endforeach; ?></ul>
    <?php else: ?><p class="empty">No penalties. Keep it up.</p><?php endif; ?>
    <p class="hint">A penalty is only given after an administrator confirms deliberate misuse. It never takes more than your available points.</p>
  </div>
</section>

<!-- ALERTS -->
<section class="view g12 v-full" id="v-alerts" data-title="Alert the admin" data-sub="Compartment full? Tell the admin. The bin's own sensor decides whether a compartment opens; your report helps the admin empty it sooner.">
  <div class="card s5"><h3>Report a full bin</h3>
    <?= bin_lines($pdo, false, (int)$me['is_simulated']) ?>
    <form class="toolbar" method="post" action="user_action.php" style="margin-top:16px">
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input type="hidden" name="act" value="send_alert">
      <?php if (count($repSt) > 1): ?><select class="sel" name="station" aria-label="Which bin station">
        <?php foreach ($repSt as $s): ?><option value="<?= (int)$s['id'] ?>"><?= h($s['code']) ?> &middot; <?= h($s['name']) ?></option><?php endforeach; ?>
      </select><?php elseif ($repSt): ?><input type="hidden" name="station" value="<?= (int)$repSt[0]['id'] ?>"><?php endif; ?>
      <select class="sel" name="bin" aria-label="Which compartment is full">
        <?php foreach (CATS as $k => $c): ?><option value="<?= h($k) ?>"><?= h($c['name']) ?></option><?php endforeach; ?>
      </select>
      <button class="btn sm" type="submit">Report compartment full</button>
    </form>
    <p class="hint">The current sensor reading is saved with your report. Honest mistakes are never penalised; only a false report confirmed as deliberate by an administrator can cost points.</p>
  </div>
  <div class="card s7"><h3>Your reports</h3>
    <?php if ($myAl): ?>
    <div class="scroll"><table class="tbl">
      <thead><tr><th>Report</th><th>Compartment</th><th>Sent</th><th>Sensor then</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($myAl as $a): ?>
        <tr>
          <td><b><?= h($a['reference']) ?></b></td>
          <td><?= h(CATS[$a['bin']]['name'] ?? $a['bin']) ?><?= $a['station_code'] ? '<br><small>' . h($a['station_code']) . '</small>' : '' ?></td><td><?= h(fmt_time($a['created_at'])) ?></td>
          <td><small><?= $a['sensor_status'] ? h(BIN_STATUS[$a['sensor_status']][0] ?? $a['sensor_status']) . ($a['sensor_fill_pct'] !== null ? ', ' . (int)$a['sensor_fill_pct'] . '%' : '') : 'no reading' ?></small></td>
          <td><?= report_pill($a['status']) ?><?= $a['review_note'] !== '' ? '<br><small>' . h($a['review_note']) . '</small>' : '' ?></td>
          <td><?= $a['status'] === 'open' ? post_btn('user_action.php', ['act' => 'cancel_alert', 'id' => $a['id']], 'Cancel report', 'btn sm ghost danger') : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><p class="empty">You have not sent any reports.</p><?php endif; ?>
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
  <div class="card s6" style="align-self:start"><h3>Close account</h3>
    <p class="sub" style="margin:0 0 14px">Your account is deactivated and you are logged out. Your points history, deposits, requests and reports are kept as records. Only an administrator can restore the account.</p>
    <?= post_btn('user_action.php', ['act' => 'delete_account'], 'Close my account', 'btn danger', 'Close your account? You will be logged out and cannot log in again unless an administrator restores it.') ?>
  </div>
</section>

<?php shell_close(['<script src="catalog.js"></script>', '<script src="guide.js"></script>']); ?>
