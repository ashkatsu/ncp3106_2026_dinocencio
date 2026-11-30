<?php
/* Shared app shell (sidebar + topbar) and small chart helpers for user.php, admin.php and bin.php. */

function icon($n) { return '<svg class="ic" aria-hidden="true"><use href="#i-' . h($n) . '"/></svg>'; }

function icon_sprite() {
  return '<svg width="0" height="0" style="position:absolute" aria-hidden="true">'
  . '<symbol id="i-home" viewBox="0 0 24 24"><path d="M3 11l9-8 9 8M5 10v10h5v-6h4v6h5V10"/></symbol>'
  . '<symbol id="i-gift" viewBox="0 0 24 24"><path d="M4 10h16v10H4zM3 7h18v3H3zM12 7v13M12 7c-2-4-6-3-5 0M12 7c2-4 6-3 5 0"/></symbol>'
  . '<symbol id="i-bell" viewBox="0 0 24 24"><path d="M6 17v-6a6 6 0 0 1 12 0v6l2 2H4zM10 21h4"/></symbol>'
  . '<symbol id="i-list" viewBox="0 0 24 24"><path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/></symbol>'
  . '<symbol id="i-users" viewBox="0 0 24 24"><path d="M16 20v-1a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v1M9.5 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7M21 20v-1a4 4 0 0 0-3-3.9M16 4.1a3.5 3.5 0 0 1 0 6.8"/></symbol>'
  . '<symbol id="i-bin" viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v6M14 11v6"/></symbol>'
  . '<symbol id="i-trophy" viewBox="0 0 24 24"><path d="M8 4h8v6a4 4 0 0 1-8 0zM8 6H4v2a3 3 0 0 0 4 2.8M16 6h4v2a3 3 0 0 1-4 2.8M12 14v4M8 21h8M10 18h4"/></symbol>'
  . '<symbol id="i-play" viewBox="0 0 24 24"><path d="M7 4l13 8-13 8z"/></symbol>'
  . '<symbol id="i-book" viewBox="0 0 24 24"><path d="M4 5a2 2 0 0 1 2-2h13v15H6a2 2 0 0 0-2 2zM4 20a2 2 0 0 0 2 1h13v-3"/></symbol>'
  . '<symbol id="i-out" viewBox="0 0 24 24"><path d="M9 4H5v16h4M16 8l4 4-4 4M20 12H9"/></symbol>'
  . '<symbol id="i-user" viewBox="0 0 24 24"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8M4 21a8 8 0 0 1 16 0"/></symbol>'
  . '<symbol id="i-chart" viewBox="0 0 24 24"><path d="M4 20V4M4 20h16M8 16v-4M12 16V8M16 16v-6"/></symbol>'
  . '<symbol id="i-check" viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></symbol>'
  . '<symbol id="i-camera" viewBox="0 0 24 24"><path d="M3 8a2 2 0 0 1 2-2h2l1.5-2h7L17 6h2a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM12 17a4 4 0 1 0 0-8 4 4 0 0 0 0 8"/></symbol>'
  . '<symbol id="i-leaf" viewBox="0 0 24 24"><path d="M5 19c0-9 5-14 15-14 0 10-5 15-14 15M5 19c3-5 6-8 10-10"/></symbol>'
  . '<symbol id="bin" viewBox="0 0 48 48"><path d="M17 5h14l1.5 3H40v4H8V8h7.5L17 5Z"/><path d="M11 15h26l-2 28H13l-2-28Zm6 5v18h3V20h-3Zm11 0v18h3V20h-3Z" fill-rule="evenodd"/></symbol>'
  . '</svg>';
}

/*
 * Prints everything from <!DOCTYPE> down to the start of the main stage.
 * $o: title, nav (list of [view|link, label, icon, badge-or-url]), user (full name), role, refresh (seconds)
 */
function shell_open($o) {
  $msg = $_GET['msg'] ?? ''; $err = $_GET['err'] ?? '';
  $name = $o['user'] ?? '';
  ?>
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($o['title']) ?> | Segbin</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700&family=Source+Sans+3:wght@400;600;700&display=swap" rel="stylesheet">
<link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="stylesheet" href="portal.css?v=3">
</head>
<body<?= !empty($o['refresh']) ? ' data-refresh="' . (int)$o['refresh'] . '"' : '' ?>>
<?php if (dev_mode()): ?><div role="status" style="background:#f6e7b4;color:#5b4300;text-align:center;font:600 13px/1 sans-serif;padding:8px">DEVELOPMENT MODE: the bin simulator is on and simulated accounts are included in totals. Set APP_ENV=production on the real bin.</div><?php endif; ?>
<?= icon_sprite() ?>
<?php if ($msg): ?><div class="toast" role="status"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="toast bad" role="alert"><?= h($err) ?></div><?php endif; ?>
<div class="app">
  <aside class="side">
    <a class="brand" href="index.html" title="Segbin home">
      <img src="assets/logo-dark.png" alt="">
      <span><span class="wm"><b>SSeg</b>Bin</span><small><?= ($o['role'] ?? '') === 'admin' ? 'Admin console' : 'Student portal' ?></small></span>
    </a>
    <span class="lbl">Menu</span>
    <?php foreach ($o['nav'] as $n):
      [$kind, $label, $ic, $x] = $n + [null, null, null, null];
      if ($kind === 'link'): ?>
      <a class="nv" href="<?= h($x) ?>"><?= icon($ic) ?><?= h($label) ?></a>
    <?php else: ?>
      <button class="nv" type="button" data-view="<?= h($kind) ?>"><?= icon($ic) ?><?= h($label) ?><?= $x ? '<span class="bd">' . (int)$x . '</span>' : '' ?></button>
    <?php endif; endforeach; ?>
    <div class="grow"></div>
    <div class="me"><span class="av"><?= h(initials($name)) ?></span><div><b><?= h($name) ?></b><small><?= ($o['role'] ?? '') === 'admin' ? 'Administrator' : 'Student' ?></small></div></div>
    <form method="post" action="logout.php" style="display:contents"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><button class="out" type="submit"><?= icon('out') ?>Log out</button></form>
  </aside>
  <div class="main">
    <header class="top">
      <div><h1 id="pgTitle"><?= h($o['title']) ?></h1><p id="pgSub"></p></div>
      <div class="r"><span class="chipx t"><i class="live"></i><span id="clock"></span></span></div>
    </header>
    <div class="stage">
<?php
}

function shell_close($scripts = []) {
  ?>
    </div>
  </div>
</div>
<script src="portal.js?v=3"></script>
<?php foreach ($scripts as $s): ?><?= $s ?>
<?php endforeach; ?>
</body></html>
<?php
}

/* accepted deposits per day for the last 7 days. $uid = one student, or null for everyone. Returns [[label, n, isToday], ...] */
function week_series($pdo, $uid = null) {
  $from = date('Y-m-d 00:00:00', strtotime('-6 days'));
  $sql = "SELECT DATE(created_at) d, COUNT(*) n FROM deposits WHERE status = 'accepted' AND created_at >= ?" . ($uid ? ' AND user_id = ?' : '') . sim_filter('user_id') . ' GROUP BY DATE(created_at)';
  $p = [$from]; if ($uid) $p[] = $uid;
  $got = [];
  foreach (rows($pdo, $sql, $p) as $r) $got[$r['d']] = (int)$r['n'];
  $out = [];
  for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $out[] = [date('D', strtotime($d)), $got[$d] ?? 0, $i === 0];
  }
  return $out;
}

function week_chart($series) {
  $max = max(1, max(array_column($series, 1)));
  $o = '<div class="bars">';
  foreach ($series as $i => [$lab, $n, $today])
    $o .= '<div class="col' . ($today ? ' today' : '') . '"><span class="v">' . $n . '</span><div class="track"><i style="--h:' . round($n / $max * 100) . ';animation-delay:' . ($i * 60) . 'ms"></i></div><small>' . h($lab) . '</small></div>';
  return $o . '</div>';
}

/* donut of accepted items per bin. $c = ['bio'=>n,'non'=>n,'rec'=>n] */
function cat_donut($c) {
  $tot = array_sum(array_map('intval', $c));
  $stops = []; $acc = 0; $leg = '';
  foreach (CATS as $k => $cat) {
    $n = (int)($c[$k] ?? 0);
    if ($tot) { $stops[] = $cat['color'] . ' ' . round($acc / $tot * 100, 2) . '% ' . round(($acc + $n) / $tot * 100, 2) . '%'; }
    $acc += $n;
    $leg .= '<span><i style="background:' . h($cat['color']) . '"></i>' . h($cat['name']) . '<b>' . $n . '</b></span>';
  }
  $bg = $tot ? 'conic-gradient(' . implode(',', $stops) . ')' : 'conic-gradient(#e6ebe1 0 100%)';
  return '<div class="mix"><div class="donut" style="background:' . $bg . '"><div><b>' . $tot . '</b><small>sorted</small></div></div><div class="leg">' . $leg . '</div></div>';
}

/* a stat tile with an icon. $tone: '' | gold | blue | red */
function stat_tile($ic, $value, $label, $tone = '', $cls = 's3') {
  return '<div class="tile ' . h($tone) . ' ' . h($cls) . '"><span class="ico">' . icon($ic) . '</span><div><b>' . h($value) . '</b><small>' . h($label) . '</small></div></div>';
}

/* one compact row per compartment (green / grey / blue) with the SENSOR status (Phase 4): fill level, Available / Full /
   Sensor error / Offline and the time of the last reading. Student reports never change this. Admin rows also show the
   number of open reports and the Done emptying button. $sim = 0/1 limits to physical / simulated stations. */
function bin_lines($pdo, $admin = false, $sim = null) {
  $st = bin_overview($pdo, $sim);
  if (!$st) return '<p class="empty">No bin station is registered yet. Fill levels appear here once the bin sends ultrasonic readings.</p>';
  $out = '';
  foreach ($st as $s) {
    if (count($st) > 1 || $s['sim']) $out .= '<p class="hint" style="margin:6px 0">' . h($s['code']) . ' &middot; ' . h($s['name']) . ($s['sim'] ? ' ' . pill('simulated', 'warn') : '') . '</p>';
    $out .= '<div class="bins3">';
    foreach (CATS as $k => $c) {
      $m = $s['comps'][$k] ?? null;
      if (!$m) continue;
      $fill = $m['state'] === 'offline' || $m['fill_pct'] === null ? null : (int)$m['fill_pct'];
      $out .= '<div class="bin-line" style="--c:' . h($c['css']) . '"><b>' . h($c['name'])
        . '<small>' . h(reading_text($m)) . ($admin && (int)$m['reports'] ? ' &middot; ' . (int)$m['reports'] . ' open report(s)' : '') . '</small>'
        . ($fill !== null ? '<span class="meter"><span style="width:' . $fill . '%"></span></span>' : '') . '</b>'
        . comp_pill($m['state'])
        . ($admin ? post_btn('admin_action.php', ['act' => 'empty', 'bin' => $k, 'station' => $s['code']], 'Done emptying', 'btn sm', 'Mark the ' . $c['name'] . ' compartment of ' . $s['code'] . ' as emptied? Its open reports are resolved; it opens again once the sensor reads it below the release level.') : '')
        . '</div>';
    }
    $out .= '</div>';
  }
  return $out;
}
