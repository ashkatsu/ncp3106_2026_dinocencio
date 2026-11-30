<?php
/* Administrator: stations, compartments, registered devices, disposal sessions and their evidence, sessions waiting for review.
   Device credentials are NEVER shown here (they are issued on the server console: tools/device.php). */
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_admin();
disposal_housekeeping();   /* enforce overdue timeouts even if the scheduler is not running */

$simSql = dev_mode() ? '' : ' AND s.is_simulated = 0';
$stations = rows($pdo, "SELECT s.*, (SELECT reference FROM disposal_sessions WHERE active_station = s.id) active_ref,
  (SELECT state FROM disposal_sessions WHERE active_station = s.id) active_state FROM stations s WHERE 1$simSql ORDER BY s.is_simulated, s.code");
$comps = []; foreach (rows($pdo, 'SELECT m.*, ' . fresh_sql() . ' fresh, TIMESTAMPDIFF(SECOND, m.availability_at, NOW()) age FROM compartments m ORDER BY m.station_id, m.id') as $c) $comps[$c['station_id']][] = $c;
$devices = rows($pdo, "SELECT d.*, s.code station_code, TIMESTAMPDIFF(SECOND, d.last_heartbeat_at, NOW()) hb_age FROM devices d JOIN stations s ON s.id = d.station_id WHERE 1$simSql ORDER BY s.code, d.device_type, d.device_uid");
$review = rows($pdo, "SELECT ds.*, s.code station_code, u.full_name FROM disposal_sessions ds JOIN stations s ON s.id = ds.station_id JOIN users u ON u.id = ds.user_id WHERE ds.state = 'NEEDS_REVIEW'$simSql ORDER BY ds.id");
$fs = preg_replace('/[^A-Z_]/', '', (string)($_GET['state'] ?? ''));
$sessions = rows($pdo, "SELECT ds.*, s.code station_code, u.full_name FROM disposal_sessions ds JOIN stations s ON s.id = ds.station_id JOIN users u ON u.id = ds.user_id WHERE 1$simSql"
  . ($fs !== '' ? ' AND ds.state = ' . $pdo->quote($fs) : '') . ' ORDER BY ds.id DESC LIMIT 150');
$ref = (string)($_GET['session'] ?? '');
$one = $ref !== '' ? (rows($pdo, "SELECT ds.*, s.code station_code, s.is_simulated st_sim, u.full_name, m.category comp_cat FROM disposal_sessions ds JOIN stations s ON s.id = ds.station_id JOIN users u ON u.id = ds.user_id LEFT JOIN compartments m ON m.id = ds.compartment_id WHERE ds.reference = ?$simSql", [$ref])[0] ?? null) : null;
$events = $one ? rows($pdo, 'SELECT e.*, d.device_uid, u.full_name actor FROM disposal_events e LEFT JOIN devices d ON d.id = e.device_id LEFT JOIN users u ON u.id = e.actor_user_id WHERE e.session_id = ? ORDER BY e.id', [$one['id']]) : [];
$cmds = $one ? rows($pdo, 'SELECT * FROM device_commands WHERE session_id = ? ORDER BY id', [$one['id']]) : [];
$offline = 60;
$dsPill = fn($s) => pill(...(DS_LABELS[$s] ?? [$s, '']));

shell_open([
  'title' => 'Stations and devices', 'user' => $_SESSION['name'] ?? 'Admin', 'role' => 'admin',
  'nav' => [
    ['link', 'Dashboard', 'home', 'admin.php'],
    ['review', 'Needs review', 'bell', count($review)],
    ['stations', 'Stations', 'bin'],
    ['devices', 'Devices', 'list'],
    ['sessions', 'Disposal sessions', 'chart'],
    ...($one ? [['session', 'Session ' . $one['reference'], 'book']] : []),
    ...(dev_mode() ? [['link', 'Bin simulator', 'bin', 'bin.php']] : []),
    ['link', 'Audit history', 'book', 'audit.php'],
  ],
]);
$flagList = function ($f) { $o = ''; foreach (array_filter(explode(',', (string)$f)) as $x) $o .= pill(DS_FLAGS[$x] ?? $x, 'warn') . ' '; return $o; };
?>
<section class="view v-full" id="v-review" data-title="Needs review" data-sub="The bin could not confirm a safe physical state. The station stays blocked until you have inspected it. No points or penalties are applied automatically.">
  <div class="card"><h3>Sessions waiting for an administrator <small><?= count($review) ?></small></h3>
  <?php if ($review): ?><div class="scroll"><table class="tbl"><thead><tr><th>Session</th><th>Station</th><th>Student</th><th>Why</th><th>Evidence</th><th>Decision</th></tr></thead><tbody>
  <?php foreach ($review as $r): $canAward = (int)$r['deposit_verified'] && (int)$r['verification_trusted']; ?>
    <tr><td><a href="stations.php?session=<?= h($r['reference']) ?>#session"><b><?= h($r['reference']) ?></b></a><?= (int)$r['is_simulated'] ? '<br><small>simulated</small>' : '' ?></td>
      <td><?= h($r['station_code']) ?></td><td><?= h($r['full_name']) ?></td><td><?= h($r['end_reason']) ?><br><?= $flagList($r['flags']) ?></td>
      <td><small>item <?= h($r['label'] ?: '-') ?> (<?= h($r['category'] ?: '-') ?>)<br>deposit <?= $canAward ? 'verified (' . h($r['verification_source']) . ')' : ($r['verification_source'] ? 'reported by ' . h($r['verification_source']) . ', not trusted' : 'not verified') ?></small></td>
      <td><form method="post" action="station_action.php" class="stack">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="review"><input type="hidden" name="ref" value="<?= h($r['reference']) ?>">
        <label class="hint"><input type="checkbox" name="closed" value="1" required> I inspected the bin: every compartment is physically closed and nothing is stuck</label>
        <input class="inp sm" name="note" minlength="5" maxlength="250" required placeholder="what did you find? (required)">
        <div><button class="btn sm ghost" name="outcome" value="no_award" type="submit">Release, no points</button>
        <?php if ($canAward): ?><button class="btn sm" name="outcome" value="award" type="submit">Release and award (verified deposit)</button><?php endif; ?></div>
        <p class="hint">A penalty is a separate decision (Points and penalties), only for confirmed deliberate abuse, with this session reference as the incident.</p>
      </form></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php else: ?><p class="empty">Nothing is waiting for review.</p><?php endif; ?></div>
</section>

<section class="view g12" id="v-stations" data-title="Stations" data-sub="One row per bin. Compartments open only when their ultrasonic sensor reports Available (fail closed: Full, Sensor error and Offline never open).">
  <?php foreach ($stations as $s): ?>
  <div class="card s6"><h3><?= h($s['code']) ?> &middot; <?= h($s['name']) ?> <small><?= (int)$s['is_simulated'] ? pill('simulated', 'warn') : pill('physical') ?> <?= $s['status'] === 'active' ? pill('active', 'ok') : pill($s['status'], 'bad') ?></small></h3>
    <div class="body">
      <p><?= $s['active_ref'] ? 'In use: <a href="stations.php?session=' . h($s['active_ref']) . '#session">' . h($s['active_ref']) . '</a> ' . $dsPill($s['active_state']) : 'Idle (no active session).' ?></p>
      <?php if ($s['fault'] !== ''): ?><p><?= pill('Fault', 'bad') ?> <?= h($s['fault']) ?></p>
        <form method="post" action="station_action.php" class="inline"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="clear_fault"><input type="hidden" name="code" value="<?= h($s['code']) ?>">
          <input class="inp sm" name="note" minlength="5" maxlength="250" required placeholder="inspection note"><button class="btn sm ghost" type="submit">Inspected: clear fault</button></form><?php endif; ?>
      <ul class="mini-list"><?php foreach ($comps[$s['id']] ?? [] as $c): ?>
        <li style="--c:<?= h(CATS[$c['category']]['css']) ?>"><span><?= h(CATS[$c['category']]['name']) ?> <small>servo: <?= $c['servo_channel'] ? h($c['servo_channel']) : 'not confirmed' ?> &middot; sensor: <?= $c['empty_distance_cm'] !== null ? 'empty ' . h((float)$c['empty_distance_cm']) . ' cm, full ' . h((float)$c['full_distance_cm']) . ' cm' : 'not calibrated' ?></small></span>
          <em><?= comp_pill(comp_status($c)) ?> <?= h(reading_text($c)) ?><?= $c['availability_source'] ? ' (' . h($c['availability_source']) . ')' : '' ?> &middot; lid <?= h($c['position']) ?></em></li><?php endforeach; ?></ul>
      <form method="post" action="station_action.php" class="toolbar"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="calibrate"><input type="hidden" name="code" value="<?= h($s['code']) ?>">
        <select class="sel" name="cat" aria-label="Compartment"><?php foreach (CATS as $k => $cc): ?><option value="<?= h($k) ?>"><?= h($cc['name']) ?></option><?php endforeach; ?></select>
        <input class="inp sm" name="empty" type="number" step="0.1" min="5" max="500" required placeholder="empty cm" aria-label="Distance when empty (cm)">
        <input class="inp sm" name="full" type="number" step="0.1" min="0" max="495" required placeholder="full cm" aria-label="Distance when full (cm)">
        <button class="btn sm ghost" type="submit">Save calibration</button></form>
      <p class="hint">Measure on the real bin: sensor to the bottom of the empty compartment, and the distance at which it should count as 100% full. Saving waits for a new reading (Offline until then).</p>
      <?php if ((int)$s['is_simulated'] && dev_mode()): ?><p><?= (int)$s['dev_availability_bypass'] ? pill('Development availability bypass is ON', 'bad') : 'Availability bypass off.' ?>
        <?= post_btn('station_action.php', ['act' => 'bypass', 'code' => $s['code'], 'on' => (int)$s['dev_availability_bypass'] ? 0 : 1], (int)$s['dev_availability_bypass'] ? 'Turn bypass off' : 'Turn bypass on', 'btn sm ghost', 'Development only, simulated station only, audited. Continue?') ?></p><?php endif; ?>
      <p><?= post_btn('station_action.php', ['act' => 'recover', 'code' => $s['code']], 'Ask the bin to close all compartments', 'btn sm ghost', 'The firmware closes only where it is safe (obstruction check). Continue?') ?></p>
    </div></div>
  <?php endforeach; ?>
  <form class="card s6 stack" method="post" action="station_action.php"><h3>Register a physical station</h3>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="station_add">
    <label class="fld">Code<input name="code" required pattern="[A-Za-z0-9][A-Za-z0-9-]{1,29}" placeholder="ST-01"></label>
    <label class="fld">Name<input name="name" required minlength="2" maxlength="100" placeholder="Main lobby bin"></label>
    <label class="fld">Location<input name="location" maxlength="150"></label>
    <div><button class="btn sm" type="submit">Create station</button></div>
    <p class="hint">Compartments bio / non / rec are created with no servo mapping (the hardware team confirms it later).</p></form>
</section>

<section class="view v-full" id="v-devices" data-title="Devices" data-sub="Each ESP32 and camera kiosk has its own credential. Revoking stops it immediately.">
  <div class="card"><h3>Registered devices <small><?= count($devices) ?></small></h3>
  <?php if ($devices): ?><div class="scroll"><table class="tbl"><thead><tr><th>Device</th><th>Station</th><th>Type</th><th>Status</th><th>Credential</th><th>Last heartbeat</th><th>Firmware / faults</th><th></th></tr></thead><tbody>
  <?php foreach ($devices as $d): ?>
    <tr><td><b><?= h($d['device_uid']) ?></b><br><small><?= h($d['name']) ?><?= (int)$d['is_simulated'] ? ' &middot; simulated' : '' ?></small></td><td><?= h($d['station_code']) ?></td><td><?= h(DEVICE_TYPES[$d['device_type']] ?? $d['device_type']) ?></td>
      <td><?= pill(...DEVICE_STATUSES[$d['status']]) ?></td><td><small><?= (int)$d['cred_version'] ? 'v' . (int)$d['cred_version'] . ' &middot; ' . h($d['cred_fingerprint']) . '<br>' . h(fmt_time($d['cred_issued_at'])) : 'none issued' ?></small></td>
      <td><?= $d['last_heartbeat_at'] ? h(fmt_time($d['last_heartbeat_at'])) . ' ' . ((int)$d['hb_age'] > $offline ? pill('offline', 'bad') : pill('online', 'ok')) : '<small>never</small>' ?></td>
      <td><small><?= h($d['firmware_version'] ?: '-') ?><?= $d['fault_status'] !== '' ? '<br>' . pill($d['fault_status'], 'bad') : '' ?></small></td>
      <td><?php if ($d['status'] !== 'active' && $d['status'] !== 'revoked' && (int)$d['cred_version']): ?><?= post_btn('station_action.php', ['act' => 'device', 'uid' => $d['device_uid'], 'to' => 'active'], 'Enable') ?><?php endif; ?>
        <?php if ($d['status'] === 'active'): ?><?= post_btn('station_action.php', ['act' => 'device', 'uid' => $d['device_uid'], 'to' => 'disabled', 'reason' => 'disabled by an administrator'], 'Disable', 'btn sm ghost') ?><?php endif; ?>
        <?php if ($d['status'] !== 'revoked'): ?><?= post_btn('station_action.php', ['act' => 'device', 'uid' => $d['device_uid'], 'to' => 'revoked', 'reason' => 'revoked by an administrator'], 'Revoke', 'btn sm ghost danger', 'Revoke ' . $d['device_uid'] . '? Its credential stops working immediately and cannot be re-enabled (a new one must be issued on the server).') ?><?php endif; ?>
        <?php if (!(int)$d['cred_version'] || $d['status'] === 'revoked'): ?><br><small>Issue a credential on the server: <code>php tools/device.php <?= (int)$d['cred_version'] ? 'rotate' : 'issue' ?> <?= h($d['device_uid']) ?></code></small><?php endif; ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php else: ?><p class="empty">No devices registered.</p><?php endif; ?></div>
  <form class="card stack" method="post" action="station_action.php"><h3>Register a device</h3>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="act" value="device_add">
    <div class="fgrid"><label class="fld">Station<select name="station" required><?php foreach ($stations as $s): if ((int)$s['is_simulated']) continue; ?><option><?= h($s['code']) ?></option><?php endforeach; ?></select></label>
    <label class="fld">Type<select name="type"><?php foreach (DEVICE_TYPES as $k => $v): ?><option value="<?= h($k) ?>"><?= h($v) ?></option><?php endforeach; ?></select></label>
    <label class="fld">Name<input name="name" required minlength="2" maxlength="100" placeholder="Lobby ESP32"></label>
    <label class="fld">Device id (optional)<input name="uid" maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]{2,39}" placeholder="esp32-lobby-01"></label></div>
    <div><button class="btn sm" type="submit">Register (disabled)</button></div>
    <p class="hint">The credential is created on the server console only: <code>docker compose exec web php tools/device.php issue &lt;device id&gt;</code>. It is never shown in the website.</p></form>
</section>

<section class="view v-full" id="v-sessions" data-title="Disposal sessions" data-sub="Every RFID tap that started a session, newest first. Failed or abandoned sessions are not, by themselves, evidence of cheating.">
  <div class="card"><h3>Sessions <small><?= count($sessions) ?> shown</small></h3>
    <form class="toolbar" method="get" action="stations.php#sessions"><select class="sel" name="state" onchange="this.form.submit()" aria-label="Filter by state"><option value="">All states</option>
      <?php foreach (array_merge(DS_FINAL, ['NEEDS_REVIEW', 'AWAITING_DETECTION', 'OPEN_REQUESTED', 'AWAITING_DEPOSIT', 'CLOSE_REQUESTED']) as $x): ?><option <?= $fs === $x ? 'selected' : '' ?>><?= h($x) ?></option><?php endforeach; ?></select></form>
    <?php if ($sessions): ?><div class="scroll"><table class="tbl"><thead><tr><th>Session</th><th>Station</th><th>Student</th><th>Item</th><th>State</th><th>Points</th><th>Started</th><th>Flags</th></tr></thead><tbody>
    <?php foreach ($sessions as $x): ?><tr><td><a href="stations.php?session=<?= h($x['reference']) ?>#session"><?= h($x['reference']) ?></a><?= (int)$x['is_simulated'] ? '<br><small>simulated</small>' : '' ?></td><td><?= h($x['station_code']) ?></td><td><?= h($x['full_name']) ?></td>
      <td><?= h($x['label'] ?: '-') ?><?= $x['category'] ? '<br><small>' . h(CATS[$x['category']]['name']) . ' ' . h(round((float)$x['confidence'] * 100)) . '%</small>' : '' ?></td><td><?= $dsPill($x['state']) ?><?= $x['end_reason'] ? '<br><small>' . h($x['end_reason']) . '</small>' : '' ?></td>
      <td><?= (int)$x['points_awarded'] ?></td><td><?= h(fmt_time($x['created_at'])) ?></td><td><?= $flagList($x['flags']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php else: ?><p class="empty">No sessions.</p><?php endif; ?></div>
</section>

<?php if ($one): ?>
<section class="view v-full" id="v-session" data-title="Session <?= h($one['reference']) ?>" data-sub="Evidence trail (append-only). No images or video are stored.">
  <div class="card"><h3><?= h($one['reference']) ?> <small><?= $dsPill($one['state']) ?> <?= (int)$one['is_simulated'] ? pill('simulated', 'warn') : '' ?></small></h3><div class="body">
    <p>Station <b><?= h($one['station_code']) ?></b> &middot; student <b><?= h($one['full_name']) ?></b> (card <?= h($one['card_uid']) ?>) &middot; started <?= h(fmt_time($one['created_at'])) ?><?= $one['ended_at'] ? ' &middot; ended ' . h(fmt_time($one['ended_at'])) : '' ?></p>
    <p>Item <b><?= h($one['label'] ?: '-') ?></b> <?= $one['category'] ? '(' . h(CATS[$one['category']]['name']) . ', confidence ' . h(round((float)$one['confidence'] * 100)) . '%, source ' . h($one['classification_source']) . ')' : '' ?> &middot; availability <?= h($one['availability_basis'] ?: '-') ?></p>
    <p>Deposit: <?= (int)$one['deposit_verified'] ? 'verified by ' . h($one['verification_source']) : ($one['verification_source'] ? 'reported by ' . h($one['verification_source']) . ' (not an accepted proof yet)' : 'not verified') ?> &middot; close: <?= h($one['close_result'] ?: '-') ?>, lid <?= h($one['close_position'] ?: '-') ?> <?= $one['close_position_source'] ? '(' . h($one['close_position_source']) . ')' : '' ?> &middot; points <?= (int)$one['points_awarded'] ?><?= $one['ledger_id'] ? ' (ledger #' . (int)$one['ledger_id'] . ')' : '' ?></p>
    <?= $one['end_reason'] ? '<p>Reason: ' . h($one['end_reason']) . '</p>' : '' ?><?= $one['flags'] ? '<p>' . $flagList($one['flags']) . '</p>' : '' ?>
    <?= $one['review_note'] !== '' ? '<p>Review: ' . h($one['review_note']) . '</p>' : '' ?>
  </div></div>
  <div class="card"><h3>Hardware commands</h3><div class="scroll"><table class="tbl"><thead><tr><th>Command</th><th>Action</th><th>Status</th><th>Delivered</th><th>Acknowledgement</th><th>Lid position evidence</th></tr></thead><tbody>
    <?php foreach ($cmds as $c): ?><tr><td><small><?= h($c['command_id']) ?></small></td><td><?= h($c['action']) ?></td><td><?= h($c['status']) ?></td><td><?= $c['delivered_at'] ? h(fmt_time($c['delivered_at'])) . ' (' . (int)$c['delivery_count'] . 'x)' : '-' ?></td>
      <td><?= h($c['ack_result'] ?: '-') ?> <small><?= h($c['ack_detail']) ?></small></td><td><?= h($c['ack_position'] ?: '-') ?> <small><?= h($c['ack_position_source'] ?: 'no sensor') ?></small></td></tr><?php endforeach; ?></tbody></table></div></div>
  <div class="card"><h3>Events</h3><div class="scroll"><table class="tbl"><thead><tr><th>#</th><th>Time</th><th>Kind</th><th>What</th><th>Transition</th><th>By</th><th>Details</th></tr></thead><tbody>
    <?php foreach ($events as $e): ?><tr><td><?= (int)$e['id'] ?></td><td><?= h(fmt_time($e['created_at'])) ?></td><td><?= h($e['kind']) ?></td><td><?= h($e['code']) ?></td><td><?= $e['to_state'] ? h(($e['from_state'] ?: '-') . ' -> ' . $e['to_state']) : '' ?></td>
      <td><small><?= h($e['device_uid'] ?: ($e['actor'] ?: 'server')) ?></small></td><td><small><?= h((string)$e['detail']) ?></small></td></tr><?php endforeach; ?></tbody></table></div></div>
</section>
<?php endif; ?>
<?php shell_close(); ?>
