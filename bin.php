<?php
/* Bin simulator: stands in for the ESP32 + RFID reader + camera + LED + buzzer until the hardware is ready. */
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_admin();   /* the simulator is an administrator tool, and only in development mode */
require_dev();

$isAdmin = true;
$dash = $isAdmin ? 'admin.php' : 'user.php';
/* simulated cards only (reserved dev range); real cards are used on the hardware, not here */
$cards = rows($pdo, 'SELECT full_name, rfid, role FROM users WHERE is_simulated = 1 ORDER BY role, full_name', []);
$items = array_column(ITEMS, 0);
sort($items);
$catJs = [];
foreach (CATS as $k => $c) $catJs[$k] = ['name' => $c['name'], 'css' => $c['css']];

shell_open([
  'title' => 'Bin simulator', 'user' => $_SESSION['name'] ?? '', 'role' => $isAdmin ? 'admin' : 'student',
  'nav' => [
    ['link', 'Dashboard', 'home', $dash],
    ['sim', 'Bin simulator', 'bin'],
    ['link', 'Camera', 'camera', 'camera.php'],
    ['link', 'Public home', 'leaf', 'index.html'],
  ],
]);
?>
<section class="view g12 sim-grid" id="v-sim" data-title="Bin simulator" data-sub="Stands in for the ESP32, RFID reader, camera, LED and buzzer until the hardware is ready.">
  <div class="card sorter" id="console">
    <div class="sorter-head"><span>Bin console</span><span class="balance"><b id="binBal">-</b>EcoPoints</span></div>
    <div class="body">
      <div class="sim-step">
        <label for="binCard">1. Tap ID</label>
        <div class="sim-row">
          <select class="sel dark" id="binCard">
            <?php foreach ($cards as $c): ?><option value="<?= h($c['rfid']) ?>"><?= h($c['full_name']) ?> &middot; <?= h($c['rfid']) ?><?= $c['role'] === 'admin' ? ' (admin)' : '' ?></option><?php endforeach; ?>
            <option value="9999999999">Unknown card &middot; 9999999999</option>
          </select>
          <button class="btn sm light" id="binTap" type="button">Tap</button>
        </div>
      </div>
      <div class="sim-step">
        <label for="binItem">2. Item shown to the camera</label>
        <select class="sel dark" id="binItem"><?php foreach ($items as $i): ?><option><?= h($i) ?></option><?php endforeach; ?></select>
      </div>
      <p class="feedback" id="binFb" role="status">Tap an ID to begin.</p>
      <div class="sim-step"><label>3. Choose the compartment</label></div>
      <div class="bins" id="binBtns">
        <button class="bin" data-type="bio"><svg><use href="#bin"/></svg>Biodegradable<em>+<?= cat_points('bio') ?> points</em></button>
        <button class="bin" data-type="non"><svg><use href="#bin"/></svg>Non-biodegradable<em>+<?= cat_points('non') ?> points</em></button>
        <button class="bin" data-type="rec"><svg><use href="#bin"/></svg>Recyclable<em>+<?= cat_points('rec') ?> points</em></button>
      </div>
    </div>
  </div>

  <aside class="sim-side s-side">
    <div class="card">
      <h3>Indicators</h3>
      <div class="hw">
        <div class="hw-item"><div class="led" id="led"></div><span id="ledTxt">LED off</span></div>
        <div class="hw-item"><div class="buzzer" id="buzzer">OFF</div><span id="buzzTxt">Buzzer off</span></div>
      </div>
      <p class="hint">LED lights in the bin's colour when the deposit is correct. The buzzer sounds when the camera sees an item whose bin is reported full.</p>
    </div>
    <div class="card"><h3>Bin status</h3><div class="body"><ul class="mini-list" id="simBins"></ul></div></div>
    <div class="card"><h3>Recent deposits</h3><div class="body"><ul class="mini-list" id="simRecent"></ul></div></div>
  </aside>
</section>

<?php shell_close([
  '<script>window.BIN = { csrf: ' . json_encode(csrf()) . ', cats: ' . json_encode($catJs) . ' };</script>',
  '<script src="bin.js"></script>',
]); ?>
