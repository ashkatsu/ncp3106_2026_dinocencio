<?php
/* Bin simulator (development only): acts as the simulated ESP32 bin controller and camera kiosk of a simulated station and
   drives the real Phase 3 disposal-session state machine step by step (bin_api.php -> device_dispatch()). */
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_admin();
require_dev();

$stations = rows($pdo, 'SELECT code, name, dev_availability_bypass FROM stations WHERE is_simulated = 1 ORDER BY code');
$cards = rows($pdo, "SELECT full_name, rfid, role, status FROM users WHERE is_simulated = 1 ORDER BY role, full_name");
$items = array_column(ITEMS, 0); sort($items);
$catJs = []; foreach (CATS as $k => $c) $catJs[$k] = ['name' => $c['name'], 'css' => $c['css']];

shell_open([
  'title' => 'Bin simulator', 'user' => $_SESSION['name'] ?? '', 'role' => 'admin',
  'nav' => [
    ['link', 'Dashboard', 'home', 'admin.php'],
    ['sim', 'Bin simulator', 'bin'],
    ['link', 'Stations and devices', 'list', 'stations.php'],
    ['link', 'Camera', 'camera', 'camera.php'],
  ],
]);
?>
<section class="view g12 sim-grid" id="v-sim" data-title="Bin simulator" data-sub="Development only. Plays the simulated ESP32 and camera kiosk of a simulated station against the real disposal-session backend.">
<?php if (!$stations): ?>
  <div class="card s12"><h3>No simulated station yet</h3><div class="body"><p>Create it once on the server:</p><pre>docker compose exec web php tools/device.php seed-sim</pre><p class="hint">Needs DEVICE_CRED_KEY in .env (php tools/device.php keygen).</p></div></div>
<?php else: ?>
  <div class="card sorter" id="console">
    <div class="sorter-head"><span>Station <select class="sel dark" id="simStation"><?php foreach ($stations as $s): ?><option value="<?= h($s['code']) ?>"><?= h($s['code']) ?></option><?php endforeach; ?></select></span><span class="balance"><b id="simState">IDLE</b>session</span></div>
    <div class="body">
      <div class="sim-step"><label for="binCard">1. ESP32: RFID tap</label>
        <div class="sim-row"><select class="sel dark" id="binCard">
          <?php foreach ($cards as $c): ?><option value="<?= h($c['rfid']) ?>"><?= h($c['full_name']) ?> &middot; <?= h($c['rfid']) ?><?= $c['role'] === 'admin' ? ' (admin)' : '' ?><?= $c['status'] !== 'active' ? ' (disabled)' : '' ?></option><?php endforeach; ?>
          <option value="9000000999">Unknown simulated card &middot; 9000000999</option><option value="bad uid!">Malformed UID</option>
        </select><button class="btn sm light" data-op="tap" type="button">Tap</button></div></div>
      <div class="sim-step"><label>2. ESP32: ultrasonic readings (simulated sensor; the server applies the same thresholds as for the real bin)</label>
        <div class="sim-row"><?php foreach (CATS as $k => $c): ?><select class="sel dark" data-fill="<?= h($k) ?>" aria-label="<?= h($c['name']) ?> fill level">
          <option value="30"><?= h($c['name']) ?>: 30% (available)</option><option value="95">95% (full)</option><option value="85">85% (between the thresholds)</option><option value="5">5% (emptied)</option><option value="error">sensor error</option><option value="noise">noisy echoes</option></select><?php endforeach; ?>
        <button class="btn sm light" data-op="reading" type="button">Send reading</button><button class="btn sm light" data-op="offline" type="button">Sensor goes offline</button></div>
        <p class="hint">Full at <?= (int)setting_int('fill_full_percent') ?>%, available again below <?= (int)setting_int('fill_release_percent') ?>%, offline after <?= (int)setting_int('availability_max_age_seconds') ?> s without a reading. The simulated station uses simulated calibration values.</p></div>
      <div class="sim-step"><label for="binItem">3. Camera kiosk: classification (simulated)</label>
        <div class="sim-row"><select class="sel dark" id="binItem"><?php foreach ($items as $i): ?><option><?= h($i) ?></option><?php endforeach; ?><option>unknown widget</option></select>
        <input class="inp sm" id="binConf" type="number" min="0" max="1" step="0.01" value="0.92" aria-label="confidence"><button class="btn sm light" data-op="classify" type="button">Classify</button></div></div>
      <div class="sim-step"><label>4. ESP32: commands</label>
        <div class="sim-row"><button class="btn sm light" data-op="poll" type="button">Poll</button>
          <select class="sel dark" id="ackPos" aria-label="lid position evidence"><option value="open">lid sensor: open</option><option value="closed">lid sensor: closed</option><option value="unknown">no lid sensor (unknown)</option></select>
          <button class="btn sm light" data-op="ack" data-result="done" type="button">Ack done</button><button class="btn sm light" data-op="ack" data-result="failed" type="button">Ack failed</button></div>
        <p class="hint" id="simCmd">No command fetched yet.</p></div>
      <div class="sim-step"><label>5. ESP32: deposit verification (simulated sensor)</label>
        <div class="sim-row"><select class="sel dark" id="verCat"><option value="">opened compartment</option><?php foreach (CATS as $k => $c): ?><option value="<?= h($k) ?>"><?= h($c['name']) ?></option><?php endforeach; ?></select>
        <button class="btn sm light" data-op="verify" type="button">Deposit detected</button><button class="btn sm light" data-op="repeat" type="button">Resend last event</button></div></div>
      <div class="sim-step"><label>Faults and recovery</label>
        <div class="sim-row"><button class="btn sm light" data-op="cancel" type="button">Student cancels</button><button class="btn sm light" data-op="timeout" type="button">Deadline now</button>
          <button class="btn sm light" data-op="restart" data-pos="closed" type="button">ESP32 restart (lid closed)</button><button class="btn sm light" data-op="restart" data-pos="unknown" type="button">ESP32 restart (lid unknown)</button></div></div>
      <div class="sim-step"><button class="btn sm" data-op="auto" type="button">Run a complete successful disposal</button></div>
      <p class="feedback" id="binFb" role="status">Tap a card to begin.</p>
    </div>
  </div>
  <aside class="sim-side s-side">
    <div class="card"><h3>Session</h3><div class="body"><ul class="mini-list" id="simSession"></ul></div></div>
    <div class="card"><h3>Compartments</h3><div class="body"><ul class="mini-list" id="simComp"></ul></div></div>
    <div class="card"><h3>Commands</h3><div class="body"><ul class="mini-list" id="simCmds"></ul></div></div>
    <div class="card"><h3>Event log</h3><div class="body"><ul class="mini-list" id="simEvents"></ul></div></div>
    <div class="card"><h3>Recent sessions</h3><div class="body"><ul class="mini-list" id="simRecent"></ul></div></div>
  </aside>
<?php endif; ?>
</section>
<?php shell_close([
  '<script>window.BIN = { csrf: ' . json_encode(csrf()) . ', cats: ' . json_encode($catJs) . ' };</script>',
  '<script src="bin.js?v=4"></script>',
]); ?>
