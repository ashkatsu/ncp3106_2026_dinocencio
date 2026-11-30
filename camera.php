<?php
/* Camera preview + detection panel. Shows the Iriun virtual webcam, grabs frames, and sends them to infer_api.php. */
require __DIR__ . '/config.php';
require __DIR__ . '/layout.php';
require_admin();   /* camera diagnostics are for administrators only */

$isAdmin = true;
$dash = $isAdmin ? 'admin.php' : 'user.php';

shell_open([
  'title' => 'Camera', 'user' => $_SESSION['name'] ?? '', 'role' => $isAdmin ? 'admin' : 'student',
  'nav' => [
    ['link', 'Dashboard', 'home', $dash],
    ...(dev_mode() ? [['link', 'Bin simulator', 'bin', 'bin.php']] : []),
    ['cam', 'Camera', 'camera'],
    ['link', 'Camera kiosk', 'camera', 'kiosk.php'],
    ['link', 'Public home', 'leaf', 'index.html'],
  ],
]);
?>
<section class="view g12 sim-grid" id="v-cam" data-title="Camera" data-sub="Live preview from the Iriun virtual webcam, with Roboflow detections drawn on top.">
  <div class="card sorter" id="camCard">
    <div class="sorter-head"><span>Camera feed</span><span class="chipx cam-state" id="camState"><i class="dot"></i><span id="camStateTxt">Camera off</span></span></div>
    <div class="body">
      <div class="cam-stage" id="camStage">
        <video id="camVideo" autoplay muted playsinline></video>
        <canvas id="camOverlay"></canvas>
        <div class="cam-msg" id="camMsg" role="status">
          <b id="camMsgTitle">Camera is off</b>
          <span id="camMsgText">Choose your camera and press Start camera.</span>
        </div>
      </div>

      <div class="sim-step">
        <label for="camSelect">Camera</label>
        <div class="sim-row">
          <select class="sel dark" id="camSelect" aria-label="Camera"><option value="">Looking for cameras...</option></select>
          <button class="btn sm light" id="camRefresh" type="button">Refresh</button>
        </div>
      </div>
      <div class="cam-actions">
        <button class="btn light" id="camStart" type="button">Start camera</button>
        <button class="btn line" id="camStop" type="button" disabled>Stop camera</button>
        <button class="btn light" id="camDetect" type="button" disabled>Detect once</button>
      </div>
      <p class="feedback" id="camFb" role="status">Open Iriun on the phone and the PC, then press Start camera.</p>
    </div>
  </div>

  <aside class="sim-side s-side cam-side">
    <div class="card">
      <h3>Inference server <small id="srvMode"></small></h3>
      <div class="body">
        <div class="srv-row"><span class="pill" id="srvPill">Checking</span><button class="btn sm ghost" id="srvCheck" type="button">Check again</button></div>
        <p class="hint" id="srvMsg">Checking the inference server...</p>
      </div>
    </div>
    <div class="card">
      <h3>Detections <small id="detMeta"></small></h3>
      <div class="body">
        <ul class="mini-list" id="detList"><li><span>No frame analysed yet.</span></li></ul>
        <p class="hint">Boxes and scores come straight from the model. Nothing is shown unless the model detects it.</p>
      </div>
    </div>
  </aside>
</section>

<?php shell_close([
  '<script>window.CAM = ' . json_encode(['csrf' => csrf(), 'api' => 'infer_api.php']) . ';</script>',
  '<script src="camera.js"></script>',
]); ?>
