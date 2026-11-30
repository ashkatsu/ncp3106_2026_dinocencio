/* Bin simulator: talks to bin_api.php exactly like the ESP32 will. */
(() => {
  const $ = (s, r = document) => r.querySelector(s);
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const { key, cats } = window.BIN;
  let rfid = null, timer;

  const say = (msg, kind = '') => { const f = $('#binFb'); f.className = 'feedback ' + kind; f.textContent = msg; };
  const setBal = v => { $('#binBal').textContent = v; };
  const enable = on => document.querySelectorAll('#binBtns .bin').forEach(b => { b.disabled = !on; });

  const api = async body => {
    try {
      const r = await fetch('bin_api.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ key, source: 'simulator', ...body }) });
      return await r.json();
    } catch {
      return { ok: false, status: 'error', led: null, buzzer: false, message: 'Cannot reach bin_api.php. Make sure Apache and MySQL are running and segbin_update.sql was imported.' };
    }
  };

  /* ---------- LED + buzzer ---------- */
  const resetIndicators = () => {
    $('#led').classList.remove('on'); $('#ledTxt').textContent = 'LED off';
    $('#buzzer').classList.remove('on'); $('#buzzer').textContent = 'OFF'; $('#buzzTxt').textContent = 'Buzzer off';
  };
  const indicators = r => {
    clearTimeout(timer);
    resetIndicators();
    if (r.led) {
      $('#led').style.setProperty('--c', r.led);
      $('#led').classList.add('on');
      $('#ledTxt').textContent = `LED ${r.led_name}`;
    }
    if (r.buzzer) {
      $('#buzzer').classList.add('on'); $('#buzzer').textContent = 'BZZT';
      $('#buzzTxt').textContent = 'Buzzer ON: bin full';
    }
    timer = setTimeout(resetIndicators, 2800);
  };

  /* ---------- side panel (bin status + recent deposits) ---------- */
  const render = async () => {
    try {
      const r = await (await fetch('bin_api.php?status=1')).json();
      $('#simBins').innerHTML = Object.entries(cats).map(([t, c]) =>
        `<li style="--c:${esc(c.css)}"><span>${esc(c.name)}</span>${r.full[t] ? '<em class="pill bad">Full</em>' : '<em class="pill ok">OK</em>'}</li>`).join('');
      const DEP = { accepted: 'Accepted', wrong: 'Wrong bin', blocked: 'Blocked (full)' };
      $('#simRecent').innerHTML = r.recent.length
        ? r.recent.map(x => `<li><span>${esc(x.full_name)} &middot; ${esc(x.item)}</span><em>${DEP[x.status] || x.status}${+x.points ? ' +' + x.points : ''}</em></li>`).join('')
        : '<li><span>No deposits yet.</span></li>';
    } catch { /* ignore, try again on the next refresh */ }
  };

  /* ---------- 1. tap ID ---------- */
  $('#binTap').addEventListener('click', async () => {
    rfid = null; enable(false); setBal('-'); resetIndicators();
    const r = await api({ action: 'tap', rfid: $('#binCard').value });
    if (!r.ok) return say(r.message, 'no');
    rfid = $('#binCard').value; setBal(r.points); enable(true);
    say(`Hello, ${r.name}. Pick the compartment for the item at the camera.`);
  });

  /* ---------- 3. choose compartment = drop the item ---------- */
  $('#binBtns').addEventListener('click', async e => {
    const b = e.target.closest('.bin');
    if (!b || !rfid) return;
    const r = await api({ action: 'deposit', rfid, chosen: b.dataset.type, item: $('#binItem').value });
    b.classList.remove('ok', 'no'); void b.offsetWidth; b.classList.add(r.ok ? 'ok' : 'no');
    say(r.message, r.ok ? 'ok' : 'no');
    if (r.balance != null) setBal(r.balance);
    indicators(r);
    render();
  });

  enable(false);
  render();
  setInterval(render, 5000);
})();
