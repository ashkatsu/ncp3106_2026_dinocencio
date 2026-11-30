<?php
/* Camera kiosk screen (Phase 5): the display next to a bin. Shows the Iriun camera, starts detection by itself after a valid
   RFID tap, and tells the student which compartment to use. Classification runs on the server (kiosk_api.php, lib/kiosk.php).
   Pairing: an administrator logs in on the kiosk PC, opens this page and picks the station's camera kiosk device. The admin
   login on that browser then ends; the screen keeps only a kiosk session that cannot open any portal page. */
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/lib/kiosk.php';

$who = current_user();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!$who || $who['role'] !== 'admin') { http_response_code(403); exit('Administrators only.'); }
  check_csrf();
  if (!kiosk_pair($pdo, $who, $_POST['device'] ?? '')) go('kiosk.php', 'That kiosk device is not available (it must be active, at an active station).', false);
  header('Location: kiosk.php'); exit;
}

[$dev, $why] = kiosk_device($pdo);

if (!$dev && $who && $who['role'] === 'admin') {   /* ---------- pairing (administrator) ---------- */
  $list = kiosk_pairable($pdo);
  shell_open(['title' => 'Camera kiosk', 'user' => $_SESSION['name'] ?? '', 'role' => 'admin', 'nav' => [
    ['link', 'Dashboard', 'home', 'admin.php'], ['link', 'Stations and devices', 'list', 'stations.php'], ['link', 'Camera', 'camera', 'camera.php'], ['pair', 'Camera kiosk', 'camera'],
  ]]); ?>
<section class="view g12" id="v-pair" data-title="Camera kiosk" data-sub="Turn this browser into the camera kiosk of one bin.">
  <div class="card s8"><h3>Pair this screen</h3><div class="body">
    <?php if (!$list): ?>
      <p>No active camera kiosk device. Add one on the server (<code>php tools/device.php add ST-01 camera_kiosk "Lobby kiosk"</code>) and enable it on <a href="stations.php">Stations and devices</a>.</p>
    <?php else: ?>
      <form method="post" action="kiosk.php">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <p><label for="kDev">Camera kiosk device</label><br>
        <select class="sel" id="kDev" name="device"><?php foreach ($list as $d): ?><option value="<?= h($d['device_uid']) ?>"><?= h($d['station_code'] . ' · ' . $d['station_name'] . ' · ' . $d['name'] . ' (' . $d['device_uid'] . ')' . ((int)$d['is_simulated'] ? ' [simulated]' : '')) ?></option><?php endforeach; ?></select></p>
        <p class="hint">Pairing logs you out on this browser. The kiosk then stays paired for up to <?= (int)(session_max_seconds() / 3600) ?> hours; to stop it, disable or revoke the device on Stations and devices.</p>
        <button class="btn" type="submit">Pair and start the kiosk</button>
      </form>
    <?php endif; ?>
  </div></div>
</section>
<?php shell_close(); exit; }

if (!$dev) {   /* ---------- not paired / disabled ---------- */ ?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Kiosk | Segbin</title><link rel="icon" type="image/png" href="assets/favicon.png"><link rel="stylesheet" href="portal.css?v=3">
<?php if ($why === 'kiosk_disabled'): ?><meta http-equiv="refresh" content="15"><?php endif; ?></head>
<body class="kiosk-off"><main style="min-height:100vh;display:grid;place-items:center;padding:24px;background:#0d1f16;color:#eaf3e6;text-align:center">
  <div><h1 style="font-family:var(--display)"><?= $why === 'kiosk_disabled' ? 'This bin is out of service' : 'Kiosk not set up' ?></h1>
  <p style="color:#9fbba5"><?= $why === 'kiosk_disabled' ? 'Please use another bin. Staff have been notified on the admin page.' : 'An administrator must log in on this PC and open this page to pair it with a bin.' ?></p>
  <?php if ($why !== 'kiosk_disabled'): ?><p><a class="btn light" href="login.html">Administrator login</a></p><?php endif; ?></div>
</main></body></html>
<?php exit; }

/* ---------- the kiosk ---------- */
$cats = []; foreach (CATS as $k => $c) $cats[$k] = ['name' => $c['name'], 'led' => $c['led'], 'color' => $c['color']];
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Kiosk <?= h($dev['station_code']) ?> | Segbin</title><link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="stylesheet" href="portal.css?v=3">
<style>
  body.kiosk { margin: 0; min-height: 100vh; background: linear-gradient(160deg, #12301d, #0d1f16); color: #eaf3e6; }
  .k-wrap { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); gap: 22px; padding: 22px; min-height: 100vh; box-sizing: border-box; }
  .k-wrap .cam-stage { margin: 0; align-self: start; }
  .k-panel { display: flex; flex-direction: column; gap: 14px; }
  .k-head { display: flex; justify-content: space-between; align-items: center; color: #9fbba5; font-size: 15px; }
  .k-status { font-family: var(--display); font-size: clamp(1.8rem, 3.2vw, 2.8rem); line-height: 1.1; margin: 4px 0 0; }
  .k-cat { --c: #2d5640; border: 3px solid var(--c); background: color-mix(in srgb, var(--c) 22%, #0d1f16); border-radius: 18px; padding: 18px; font-size: 1.5rem; font-weight: 700; }
  .k-cat small { display: block; font-size: 1rem; font-weight: 600; color: #cfe0d2; margin-top: 4px; }
  .k-instr { font-size: 1.3rem; color: #cfe0d2; min-height: 3.2em; }
  .k-live { font-size: 1.05rem; color: #a6dc7e; min-height: 1.5em; }
  .k-live.no { color: #ffb4a6; }
  .k-timer { height: 8px; background: #1e3d2a; border-radius: 99px; overflow: hidden; }
  .k-timer span { display: block; height: 100%; background: #7fd256; transition: width 1s linear; }
  .k-diag { margin-top: auto; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; color: #9fbba5; font-size: 13px; }
  .k-diag select { max-width: 260px; }
  @media (max-width: 900px) { .k-wrap { grid-template-columns: 1fr; } }
</style></head>
<body class="kiosk">
<main class="k-wrap">
  <div class="cam-stage" id="camStage">
    <video id="camVideo" autoplay muted playsinline></video>
    <canvas id="camOverlay"></canvas>
    <div class="cam-msg" id="camMsg" role="status"><b id="camMsgTitle">Starting the camera...</b><span id="camMsgText"></span></div>
  </div>
  <section class="k-panel" aria-live="polite">
    <div class="k-head"><span><?= h($dev['station_code'] . ' · ' . $dev['station_name']) ?></span><span class="pill" id="kInf">Checking</span></div>
    <h1 class="k-status" id="kStatus">Tap your card</h1>
    <div class="k-cat" id="kCat" hidden></div>
    <p class="k-instr" id="kInstr">Tap your student card on the reader to start.</p>
    <div class="k-timer" id="kTimer" hidden><span id="kTimerBar"></span></div>
    <p class="k-live" id="kLive"></p>
    <div class="k-diag"><label for="camSelect">Camera</label><select class="sel dark" id="camSelect"><option value="">Looking for cameras...</option></select><span id="kCamState"></span></div>
  </section>
</main>
<script>window.KIOSK = <?= json_encode(['csrf' => csrf(), 'api' => 'kiosk_api.php', 'cats' => $cats, 'detect_secs' => ds_secs('detect')]) ?>;</script>
<script src="kiosk.js"></script>
</body></html>
