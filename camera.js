/* Camera page: Iriun virtual webcam preview, frame capture, and detection drawing.
   Detections only ever come from infer_api.php (the Roboflow inference server). Nothing is simulated here. */
(() => {
  const $ = (s, r = document) => r.querySelector(s);
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const { csrf, api } = window.CAM;

  const video = $('#camVideo'), overlay = $('#camOverlay'), sel = $('#camSelect');
  const btnStart = $('#camStart'), btnStop = $('#camStop'), btnDetect = $('#camDetect'), btnRefresh = $('#camRefresh');
  const KEY = 'segbin.camera';
  const store = {
    get() { try { return localStorage.getItem(KEY) || ''; } catch { return ''; } },
    set(v) { try { localStorage.setItem(KEY, v); } catch { /* storage unavailable */ } },
  };

  let stream = null, camState = 'off', srv = { state: 'checking', max_side: 640, threshold: 0.4 };
  let busy = false, last = null;   /* last = { image:{width,height}, detections:[] } */

  const say = (msg, kind = '') => { const f = $('#camFb'); f.className = 'feedback ' + kind; f.textContent = msg; };

  /* ---------- camera state ---------- */
  const CAM_LABEL = { off: 'Camera off', starting: 'Starting...', live: 'Live', disconnected: 'Disconnected', error: 'Camera error' };
  const setCam = (state, title, text) => {
    camState = state;
    $('#camState').dataset.s = state;
    $('#camStateTxt').textContent = CAM_LABEL[state];
    const msg = $('#camMsg');
    msg.hidden = state === 'live';
    if (title) $('#camMsgTitle').textContent = title;
    if (text !== undefined) $('#camMsgText').textContent = text;
    msg.dataset.s = state;
    sync();
  };

  const sync = () => {
    const live = camState === 'live';
    btnStart.disabled = camState === 'starting' || live || !sel.value;
    btnStop.disabled = !(live || camState === 'starting' || camState === 'disconnected');
    sel.disabled = camState === 'starting';
    btnDetect.disabled = !(live && srv.state === 'ready') || busy;
    btnDetect.title = live && srv.state !== 'ready' ? 'The inference server is not ready.' : '';
  };

  const explain = e => {
    switch (e && e.name) {
      case 'NotAllowedError': case 'SecurityError':
        return ['Camera access blocked', 'Allow camera access for this site in the browser (the camera icon in the address bar), then press Start camera. The page must be opened from localhost or HTTPS.'];
      case 'NotFoundError': case 'OverconstrainedError':
        return ['Camera not found', 'The selected camera is not available. Make sure Iriun is running on the phone and the PC, then press Refresh.'];
      case 'NotReadableError': case 'AbortError':
        return ['Camera is busy', 'Another app (Zoom, OBS, another tab) may be using the camera. Close it and try again.'];
      default:
        return ['Cannot start the camera', (e && e.message) || 'Unknown camera error.'];
    }
  };

  /* ---------- device list ---------- */
  const listCameras = async () => {
    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) {
      setCam('error', 'Camera not supported', 'This browser cannot access cameras. Use a current Chrome or Edge on localhost or HTTPS.');
      sel.innerHTML = '<option value="">No camera support</option>'; sync(); return;
    }
    const prev = sel.value || store.get();
    const cams = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput');
    if (!cams.length) {
      sel.innerHTML = '<option value="">No cameras found</option>';
      if (camState !== 'live') setCam('off', 'No camera found', 'Start Iriun on the phone and the PC, then press Refresh.');
      return sync();
    }
    sel.innerHTML = cams.map((d, i) => `<option value="${esc(d.deviceId)}">${esc(d.label || 'Camera ' + (i + 1))}</option>`).join('');
    /* keep the previous pick; otherwise prefer Iriun */
    const iriun = cams.find(d => /iriun/i.test(d.label));
    const keep = cams.find(d => d.deviceId === prev);
    sel.value = (keep || iriun || cams[0]).deviceId;
    if (camState === 'off' && $('#camMsgTitle').textContent === 'No camera found')
      setCam('off', 'Camera is off', 'Choose your camera and press Start camera.');
    sync();
  };

  /* ---------- start / stop ---------- */
  const stopTracks = () => {
    if (stream) stream.getTracks().forEach(t => { t.onended = null; t.stop(); });
    stream = null; video.srcObject = null;
  };

  const start = async () => {
    if (!sel.value) return;
    stopTracks(); clearBoxes();
    setCam('starting', 'Starting camera...', 'Waiting for the video feed.');
    say('Starting the camera...');
    try {
      stream = await navigator.mediaDevices.getUserMedia({
        video: { deviceId: { exact: sel.value }, width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false,
      });
      video.srcObject = stream;
      await video.play();
      store.set(sel.value);
      const track = stream.getVideoTracks()[0];
      track.onended = () => { stopTracks(); clearBoxes(); setCam('disconnected', 'Camera disconnected', 'The camera stopped sending video. Check the Iriun connection, then press Start camera.'); say('Camera disconnected.', 'no'); };
      setCam('live');
      say(`Live: ${track.label || 'camera'}.`, 'ok');
      await listCameras();   /* labels are only available after permission is granted */
    } catch (e) {
      stopTracks();
      const [t, m] = explain(e);
      setCam('error', t, m); say(t + '.', 'no');
    }
  };

  const stop = () => {
    stopTracks(); clearBoxes();
    setCam('off', 'Camera is off', 'Choose your camera and press Start camera.');
    say('Camera stopped.');
  };

  /* ---------- frame capture (JPEG, longest side <= max_side) ---------- */
  const grab = document.createElement('canvas');
  const captureFrame = () => {
    const vw = video.videoWidth, vh = video.videoHeight;
    if (!vw || !vh) return null;
    const k = Math.min(1, srv.max_side / Math.max(vw, vh));
    grab.width = Math.round(vw * k); grab.height = Math.round(vh * k);
    grab.getContext('2d').drawImage(video, 0, 0, grab.width, grab.height);
    return { base64: grab.toDataURL('image/jpeg', 0.85).split(',')[1], width: grab.width, height: grab.height };
  };
  window.segbinCapture = captureFrame;   /* reused later when the live feed is wired to inference */

  /* ---------- inference server status ---------- */
  const PILL = { checking: ['Checking', ''], ready: ['Ready', 'ok'], unconfigured: ['Not configured', 'warn'], unavailable: ['Unavailable', 'bad'] };
  const setSrv = (state, message) => {
    srv.state = state;
    const [txt, kind] = PILL[state] || ['Error', 'bad'];
    $('#srvPill').className = 'pill ' + kind; $('#srvPill').textContent = txt;
    $('#srvMsg').textContent = message;
    sync();
  };
  const checkServer = async () => {
    setSrv('checking', 'Checking the inference server...');
    try {
      const r = await fetch(api + '?status=1', { cache: 'no-store' });
      if (r.status === 401) return setSrv('unavailable', 'Your session expired. Log in again.');
      const j = await r.json();
      srv.max_side = j.max_side || 640; srv.threshold = j.threshold ?? 0.4;
      $('#srvMode').textContent = j.mode === 'workflow' ? 'Workflow' : 'Model';
      setSrv(j.state, j.message);
    } catch {
      setSrv('unavailable', 'Cannot reach infer_api.php. Make sure Apache is running.');
    }
  };

  /* ---------- detections ---------- */
  const clearBoxes = () => {
    last = null;
    overlay.getContext('2d').clearRect(0, 0, overlay.width, overlay.height);
    $('#detList').innerHTML = '<li><span>No frame analysed yet.</span></li>'; $('#detMeta').textContent = '';
  };

  /* box sits over the video's visible picture (object-fit: contain), so work out the letterbox */
  const draw = () => {
    const dpr = window.devicePixelRatio || 1;
    const W = video.clientWidth, H = video.clientHeight;
    overlay.width = W * dpr; overlay.height = H * dpr;
    const g = overlay.getContext('2d');
    g.setTransform(dpr, 0, 0, dpr, 0, 0);
    if (!last || !video.videoWidth) return;
    const s = Math.min(W / video.videoWidth, H / video.videoHeight);
    const ox = (W - video.videoWidth * s) / 2, oy = (H - video.videoHeight * s) / 2;
    const f = video.videoWidth * s / last.image.width;   /* sent-frame pixels -> screen pixels */
    g.font = '600 13px "Source Sans 3", "Segoe UI", sans-serif'; g.textBaseline = 'top';
    last.detections.forEach(d => {
      const x = ox + (d.x - d.width / 2) * f, y = oy + (d.y - d.height / 2) * f, w = d.width * f, h = d.height * f;
      const text = `${d.label} ${(d.confidence * 100).toFixed(0)}%`;
      const tw = g.measureText(text).width + 12, ty = y >= 22 ? y - 22 : y;
      g.lineWidth = 2.5; g.strokeStyle = '#7fd256'; g.strokeRect(x, y, w, h);
      g.fillStyle = '#7fd256'; g.fillRect(x - 1, ty, tw, 22);
      g.fillStyle = '#0d1f16'; g.fillText(text, x + 5, ty + 4);
    });
  };

  const showDetections = (res) => {
    last = res; draw();
    $('#detMeta').textContent = `${res.detections.length} found · ${res.ms} ms`;
    $('#detList').innerHTML = res.detections.length
      ? res.detections.map(d => `<li><span>${esc(d.label)}</span><em>${(d.confidence * 100).toFixed(1)}%</em></li>`).join('')
      : `<li><span>Nothing detected above ${Math.round(srv.threshold * 100)}% confidence.</span></li>`;
  };

  const detect = async () => {
    if (busy || camState !== 'live') return;
    const f = captureFrame();
    if (!f) return say('The camera has no picture yet. Try again in a moment.', 'no');
    busy = true; btnDetect.textContent = 'Detecting...'; sync();
    try {
      const r = await fetch(api, { method: 'POST', cache: 'no-store', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify({ image: f.base64 }) });
      const j = await r.json();
      if (!j.ok) {
        if (j.state === 'unconfigured' || j.state === 'unavailable') setSrv(j.state, j.message);
        say(j.message, 'no');
      } else {
        showDetections(j);
        say(j.detections.length ? `Detected ${j.detections.length} item${j.detections.length > 1 ? 's' : ''}.` : 'The model found nothing in this frame.', j.detections.length ? 'ok' : '');
      }
    } catch {
      setSrv('unavailable', 'Cannot reach infer_api.php. Make sure Apache is running.');
      say('Detection failed: the server did not respond.', 'no');
    }
    busy = false; btnDetect.textContent = 'Detect once'; sync();
  };

  /* ---------- wiring ---------- */
  btnStart.addEventListener('click', start);
  btnStop.addEventListener('click', stop);
  btnDetect.addEventListener('click', detect);
  btnRefresh.addEventListener('click', () => listCameras().catch(() => {}));
  sel.addEventListener('change', () => { store.set(sel.value); if (camState === 'live') start(); sync(); });
  $('#srvCheck').addEventListener('click', checkServer);
  window.addEventListener('resize', draw);
  video.addEventListener('resize', draw);
  if (navigator.mediaDevices) navigator.mediaDevices.addEventListener('devicechange', () => listCameras().catch(() => {}));

  setCam('off', 'Camera is off', 'Choose your camera and press Start camera.');
  listCameras().catch(() => {});
  checkServer();
  setInterval(() => { if (srv.state !== 'ready' && !busy) checkServer(); }, 15000);
})();
