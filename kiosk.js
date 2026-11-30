/* Camera kiosk (Phase 5). The browser only shows the camera and sends frames; the SERVER runs the model, decides when an item
   is stable, maps it to a compartment and opens it (kiosk_api.php -> lib/kiosk.php -> Phase 3 disposal session).
   Detection starts by itself when the server reports a session waiting for an item (after a valid RFID tap) and stops as soon
   as the server stops waiting (item accepted, session ended or timed out). Nothing here can award points. */
(() => {
  const $ = s => document.querySelector(s);
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const { csrf, api, cats, detect_secs } = window.KIOSK;
  const video = $('#camVideo'), overlay = $('#camOverlay'), sel = $('#camSelect');
  const KEY = 'segbin.camera';   /* same remembered camera as the admin Camera page */
  const store = { get() { try { return localStorage.getItem(KEY) || ''; } catch { return ''; } }, set(v) { try { localStorage.setItem(KEY, v); } catch { /* ignore */ } } };

  let stream = null, cam = 'starting', maxSide = 640, inf = 'checking', sess = null, detecting = false, last = null, retry = null;

  /* ---------- camera ---------- */
  const camMsg = (title, text) => { const m = $('#camMsg'); m.hidden = !title; $('#camMsgTitle').textContent = title || ''; $('#camMsgText').textContent = text || ''; };
  const setCam = (state, title, text) => { cam = state; $('#kCamState').textContent = { live: 'Camera live', starting: 'Starting...', disconnected: 'Camera disconnected', error: 'Camera error', none: 'No camera', off: 'Camera off' }[state]; camMsg(state === 'live' ? '' : title, text); };
  const stopTracks = () => { if (stream) stream.getTracks().forEach(t => { t.onended = null; t.stop(); }); stream = null; video.srcObject = null; };
  const scheduleRetry = () => { clearTimeout(retry); retry = setTimeout(() => listCameras().then(start).catch(() => {}), 5000); };

  const listCameras = async () => {
    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) { setCam('error', 'Camera not supported', 'Use a current Chrome or Edge on localhost or HTTPS.'); return; }
    const cams = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput');
    if (!cams.length) { sel.innerHTML = '<option value="">No cameras found</option>'; return; }
    const prev = sel.value || store.get();
    sel.innerHTML = cams.map((d, i) => `<option value="${esc(d.deviceId)}">${esc(d.label || 'Camera ' + (i + 1))}</option>`).join('');
    const pick = cams.find(d => d.deviceId === prev) || cams.find(d => /iriun/i.test(d.label)) || cams[0];
    sel.value = pick.deviceId;
  };
  const start = async () => {
    clearTimeout(retry); stopTracks(); clearBoxes();
    if (!sel.value) { setCam('none', 'No camera found', 'Start Iriun on the phone and on this PC. Retrying...'); return scheduleRetry(); }
    setCam('starting', 'Starting the camera...', '');
    try {
      stream = await navigator.mediaDevices.getUserMedia({ video: { deviceId: { exact: sel.value }, width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false });
      video.srcObject = stream; await video.play(); store.set(sel.value);
      stream.getVideoTracks()[0].onended = () => { stopTracks(); clearBoxes(); setCam('disconnected', 'Camera disconnected', 'Check the Iriun connection. Reconnecting...'); render(); scheduleRetry(); };
      setCam('live');
      await listCameras();   /* labels appear only after permission */
    } catch (e) {
      stopTracks();
      const blocked = e && (e.name === 'NotAllowedError' || e.name === 'SecurityError');
      setCam('error', blocked ? 'Camera access blocked' : 'Cannot start the camera', blocked ? 'Allow camera access for this site in the browser, then reload.' : 'Is another app using the camera? Retrying...');
      if (!blocked) scheduleRetry();
    }
    render();
  };

  /* ---------- frame capture and boxes ---------- */
  const grab = document.createElement('canvas');
  const capture = () => {
    const vw = video.videoWidth, vh = video.videoHeight; if (!vw || !vh) return null;
    const k = Math.min(1, maxSide / Math.max(vw, vh));
    grab.width = Math.round(vw * k); grab.height = Math.round(vh * k);
    grab.getContext('2d').drawImage(video, 0, 0, grab.width, grab.height);
    return grab.toDataURL('image/jpeg', 0.85).split(',')[1];
  };
  const clearBoxes = () => { last = null; draw(); };
  const draw = () => {   /* same letterbox maths as camera.js */
    const dpr = window.devicePixelRatio || 1, W = video.clientWidth, H = video.clientHeight;
    overlay.width = W * dpr; overlay.height = H * dpr;
    const g = overlay.getContext('2d'); g.setTransform(dpr, 0, 0, dpr, 0, 0);
    if (!last || !last.image || !video.videoWidth) return;
    const s = Math.min(W / video.videoWidth, H / video.videoHeight), ox = (W - video.videoWidth * s) / 2, oy = (H - video.videoHeight * s) / 2;
    const f = video.videoWidth * s / last.image.width;
    g.lineWidth = 3; g.font = '600 15px "Source Sans 3", "Segoe UI", sans-serif'; g.textBaseline = 'top';
    (last.detections || []).forEach(d => {
      const x = ox + (d.x - d.width / 2) * f, y = oy + (d.y - d.height / 2) * f, t = `${d.label} ${(d.confidence * 100).toFixed(0)}%`;
      g.strokeStyle = '#7fd256'; g.strokeRect(x, y, d.width * f, d.height * f);
      g.fillStyle = '#7fd256'; g.fillRect(x - 1, y >= 24 ? y - 24 : y, g.measureText(t).width + 12, 24);
      g.fillStyle = '#0d1f16'; g.fillText(t, x + 5, (y >= 24 ? y - 24 : y) + 4);
    });
  };

  /* ---------- screen ---------- */
  const live = (msg, bad) => { const l = $('#kLive'); l.textContent = msg || ''; l.className = 'k-live' + (bad ? ' no' : ''); };
  const showCat = (key) => {
    const c = cats[key], el = $('#kCat');
    el.hidden = !c; if (!c) return;
    el.style.setProperty('--c', c.color);
    el.innerHTML = `${esc(c.name)}<small>${esc(c.led)} light</small>`;
  };
  const REASONS = {
    compartment_unavailable: 'That compartment is full or not available. Please do not deposit; keep your item and use another bin.',
    classification_failed: 'The item could not be recognised. Please sort it by hand or ask staff.',
    classification_timeout: 'Time ran out before an item was recognised. Tap your card to try again.',
  };
  const render = () => {
    const s = sess, st = s ? s.state : 'IDLE';
    let title = 'Tap your card', instr = 'Tap your student card on the reader to start.';
    showCat(s && s.category);
    switch (st) {
      case 'RFID_VALIDATED': case 'AWAITING_DETECTION':
        title = 'Show your item'; instr = 'Hold ONE item in front of the camera and keep it still.';
        if (cam !== 'live') { instr = 'The camera is not working. Nothing will open; please wait for staff or try another bin.'; }
        else if (inf !== 'ready') { instr = 'Detection is unavailable right now. Nothing will open; please try again later.'; }
        break;
      case 'ITEM_CLASSIFIED': case 'CHECKING_AVAILABILITY': title = 'Checking the compartment'; instr = 'One moment...'; break;
      case 'OPEN_REQUESTED': title = 'Opening'; instr = `Opening the ${s.category_name} compartment...`; break;
      case 'AWAITING_DEPOSIT': title = 'Drop it in now'; instr = `Put your item into the ${s.category_name} compartment (${s.led} light).`; break;
      case 'CLOSE_REQUESTED': title = 'Closing'; instr = 'Closing the compartment...'; break;
      case 'FINALIZING': title = 'Checking your deposit'; instr = 'One moment...'; break;
      case 'COMPLETED': title = 'Thank you!'; instr = s.points ? `Deposit confirmed: +${s.points} points.` : 'Deposit recorded.'; break;
      case 'REJECTED': title = 'Not accepted'; instr = REASONS[s.end_reason] || 'Please keep your item and ask staff.'; break;
      case 'EXPIRED': title = 'Time is up'; instr = REASONS[s.end_reason] || 'The session timed out. Tap your card to try again.'; break;
      case 'CANCELLED': title = 'Cancelled'; instr = 'Tap your card to start again.'; break;
      case 'FAILED': case 'NEEDS_REVIEW': title = 'Bin needs attention'; instr = 'Please do not use this bin. Staff have been notified.'; break;
    }
    $('#kStatus').textContent = title; $('#kInstr').textContent = instr;
    const timed = s && !s.final && s.secs_left !== null && st === 'AWAITING_DETECTION';
    $('#kTimer').hidden = !timed;
    if (timed) $('#kTimerBar').style.width = Math.max(0, Math.min(100, 100 * s.secs_left / detect_secs)) + '%';
    if (!s || s.final || st !== 'AWAITING_DETECTION') { if (!s) live(''); clearBoxes(); }
    const pill = $('#kInf'); pill.textContent = { ready: 'Detection ready', unconfigured: 'Detection not configured', unavailable: 'Detection unavailable', checking: 'Checking' }[inf] || 'Detection error';
    pill.className = 'pill ' + (inf === 'ready' ? 'ok' : inf === 'checking' ? '' : 'bad');
  };

  /* ---------- server ---------- */
  const poll = async () => {
    try {
      const r = await fetch(`${api}?state=1&cam=${encodeURIComponent(cam)}`, { cache: 'no-store' });
      if (r.status === 401 || r.status === 403) { location.reload(); return; }   /* unpaired / disabled: the page shows why */
      const j = await r.json();
      if (j.ok) {
        maxSide = j.max_side || 640; inf = j.inference.state;
        const was = sess && sess.ref; sess = j.session;
        if (sess && sess.ref !== was) live('');
        render();
        if (sess && sess.detect && cam === 'live' && inf === 'ready' && !detecting) detectLoop();
      }
    } catch { inf = 'unavailable'; render(); }
    setTimeout(poll, 1000);
  };

  const detectLoop = async () => {
    detecting = true;
    while (sess && sess.detect && cam === 'live' && inf === 'ready') {
      const img = capture();
      if (img) {
        try {
          const r = await fetch(api, { method: 'POST', cache: 'no-store', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify({ image: img }) });
          if (r.status === 401 || r.status === 403) { location.reload(); return; }
          const j = await r.json();
          last = j.detections ? j : null; draw();
          if (j.code === 'not_detecting' || j.detect === false) { sess = Object.assign({}, sess, { detect: false }); live(j.code === 'accepted' ? j.message : (j.code === 'not_detecting' ? '' : j.message), j.code !== 'accepted' && j.code !== 'not_detecting'); break; }
          if (!j.ok && String(j.code).startsWith('inference_')) { inf = 'unavailable'; live(j.message, true); render(); break; }
          live(j.message + (j.attempts_left !== undefined ? ` (${j.attempts_left} tries left)` : ''), ['multiple', 'low_confidence', 'unknown_label', 'ambiguous', 'bad_frame'].includes(j.code));
        } catch { live('Lost the connection to the server. Retrying...', true); await new Promise(r => setTimeout(r, 1000)); }
      }
      await new Promise(r => setTimeout(r, 250));
    }
    detecting = false;
  };

  sel.addEventListener('change', () => { store.set(sel.value); start(); });
  if (navigator.mediaDevices) navigator.mediaDevices.addEventListener('devicechange', () => { if (cam !== 'live') listCameras().then(start).catch(() => {}); });
  window.addEventListener('resize', draw);
  listCameras().then(start).catch(() => setCam('error', 'Cannot list cameras', ''));
  poll();
})();
