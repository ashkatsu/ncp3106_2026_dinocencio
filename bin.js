/* Bin simulator: plays the SIMULATED ESP32 + camera kiosk against the real disposal-session backend (bin_api.php). It holds no
   device credential: the server acts as the simulated devices, with the same state machine and rules as device_api.php. */
(() => {
  const $ = (s, r = document) => r.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  if (!$('#console')) return;
  const { csrf, cats } = window.BIN;
  const station = () => $('#simStation').value;
  const eid = () => 'sim-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
  let ref = null, cat = null, cmd = null, last = null, boot = 'sim-boot-' + Date.now().toString(36);

  const say = (msg, kind = '') => { const f = $('#binFb'); f.className = 'feedback ' + kind; f.textContent = msg; };
  const post = async body => {
    try {
      const r = await fetch('bin_api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify({ station: station(), ...body }) });
      return await r.json();
    } catch { return { ok: false, code: 'network', message: 'Cannot reach bin_api.php.' }; }
  };
  const sim = async (op, extra = {}, keepEvent = false) => {
    const body = { action: 'sim', op, ...extra };
    if (['tap', 'classify', 'verify', 'cancel', 'availability', 'reading'].includes(op) && !body.event_id) body.event_id = eid();
    if (!keepEvent && body.event_id) last = body;
    const r = await post(body);
    if (r.session) { ref = r.session.session_ref; cat = r.session.category; }
    if (op === 'poll') cmd = (r.commands || [])[0] || null;
    say(`${op}: ${r.ok ? 'OK' : 'refused'} [${r.code || ''}${r.http ? ' ' + r.http : ''}] ${r.message || ''}${r.duplicate ? ' (duplicate, nothing new)' : ''}`, r.ok ? 'ok' : 'no');
    $('#simCmd').textContent = cmd ? `Fetched: ${cmd.action} ${cmd.compartment || 'all'} (${cmd.command_id}), expires in ${Math.round(cmd.expires_in_ms / 1000)} s` : (op === 'poll' ? 'No command waiting.' : $('#simCmd').textContent);
    render();
    return r;
  };
  /* fill level -> the distance a real sensor would measure, from the station's calibration (3 samples with a little jitter).
     The server computes the status from these distances with the same rules as for the real bin. */
  let comps = [];
  const dist = (k, pct) => { const c = comps.find(x => x.category === k) || {}; const e = +c.empty_distance_cm || 100, f = +c.full_distance_cm || 10; const d = e - pct / 100 * (e - f); return [d + 0.3, d, d - 0.2].map(x => Math.round(x * 10) / 10); };
  const reading = pick => { const c = {}; Object.keys(cats).forEach(k => { const v = pick(k); c[k] = v === 'error' ? { error: 'echo_timeout' } : v === 'noise' ? { distance_cm: [dist(k, 30)[1], -1, 9999] } : { distance_cm: dist(k, +v) }; }); return c; };

  const ops = {
    tap: () => sim('tap', { uid: $('#binCard').value }),
    reading: () => sim('reading', { compartments: reading(k => $(`[data-fill="${k}"]`).value) }),
    offline: async () => { const r = await post({ action: 'sim_offline' }); say(`offline: ${r.message}`, r.ok ? 'ok' : 'no'); render(); },
    classify: () => sim('classify', { session_ref: ref, label: $('#binItem').value, confidence: +$('#binConf').value }),
    poll: () => sim('poll'),
    ack: b => cmd ? sim('ack', { command_id: cmd.command_id, result: b.dataset.result, position: $('#ackPos').value, position_source: $('#ackPos').value === 'unknown' ? '' : 'simulated' }) : say('Poll first: no command fetched.', 'no'),
    verify: () => sim('verify', { session_ref: ref, compartment: $('#verCat').value || cat || 'bio' }),
    repeat: () => last ? sim(last.op, last, true) : say('Nothing to resend yet.', 'no'),
    cancel: () => sim('cancel', { session_ref: ref }),
    timeout: async () => { const r = await post({ action: 'sim_timeout' }); say(`timeout: ${r.message}`, r.ok ? 'ok' : 'no'); render(); },
    restart: b => { boot = 'sim-boot-' + Date.now().toString(36); const p = b.dataset.pos; const c = {}; Object.keys(cats).forEach(k => { c[k] = { position: p, position_source: p === 'unknown' ? '' : 'simulated' }; }); return sim('heartbeat', { firmware: 'sim-1.0', boot_id: boot, compartments: c }); },
    auto: async () => {
      const steps = [() => ops.tap(), () => sim('reading', { compartments: reading(() => 30) }), () => ops.classify(), () => sim('poll'),
        () => sim('ack', { command_id: cmd && cmd.command_id, result: 'done', position: 'open', position_source: 'simulated' }), () => sim('verify', { session_ref: ref, compartment: cat }),
        () => sim('poll'), () => sim('ack', { command_id: cmd && cmd.command_id, result: 'done', position: 'closed', position_source: 'simulated' })];
      for (const s of steps) { const r = await s(); if (!r.ok) return; }
    },
  };
  document.querySelectorAll('[data-op]').forEach(b => b.addEventListener('click', () => ops[b.dataset.op](b)));

  const li = (a, b) => `<li><span>${a}</span><em>${b}</em></li>`;
  const render = async () => {
    try {
      const r = await (await fetch('bin_api.php?sim_state=' + encodeURIComponent(station()))).json();
      if (!r.ok) return;
      const s = r.session, active = s && !['COMPLETED', 'REJECTED', 'CANCELLED', 'EXPIRED', 'FAILED'].includes(s.state);
      $('#simState').textContent = active ? s.state : 'IDLE';
      $('#simSession').innerHTML = s ? li(esc(s.reference), esc(s.state)) + li('Item', esc(s.label || '-') + (s.category ? ' &middot; ' + esc(cats[s.category].name) : ''))
        + li('Deposit verified', s.deposit_verified == 1 ? 'yes' : 'no') + (active && s.secs_left !== null ? li('Deadline', esc(s.secs_left) + ' s') : '')
        + (s.end_reason ? li('Reason', esc(s.end_reason)) : '') + (s.flags ? li('Flags', esc(s.flags)) : '') : li('No session yet', '');
      comps = r.compartments;
      $('#simComp').innerHTML = r.compartments.map(c => `<li style="--c:${esc(cats[c.category].css)}"><span>${esc(cats[c.category].name)}</span><em>${esc(c.state)}${c.fill_pct !== null && c.state !== 'offline' ? ' ' + esc(c.fill_pct) + '%' : ''}${c.sensor_error ? ' (' + esc(c.sensor_error) + ')' : ''}${c.age !== null ? ' &middot; ' + esc(c.age) + ' s ago' : ''} &middot; lid ${esc(c.position)}</em></li>`).join('')
        + (r.station.bypass == 1 ? li('<b>Development availability bypass ON</b>', 'audited') : '') + (r.station.fault ? li('<b>Station fault</b>', esc(r.station.fault)) : '');
      $('#simCmds').innerHTML = r.commands.map(c => li(esc(c.action) + ' ' + esc(c.command_id.slice(0, 9)), esc(c.status) + (c.ack_result ? ' &middot; ' + esc(c.ack_result) + '/' + esc(c.ack_position) : ''))).join('') || li('none', '');
      $('#simEvents').innerHTML = r.events.map(e => li(esc(e.kind) + ': ' + esc(e.code), e.to_state ? esc(e.from_state || '') + ' &rarr; ' + esc(e.to_state) : '')).join('') || li('none', '');
      $('#simRecent').innerHTML = r.recent.map(x => li(esc(x.full_name) + ' &middot; ' + esc(x.reference), esc(x.state) + (+x.points_awarded ? ' +' + x.points_awarded : ''))).join('') || li('none', '');
    } catch { /* next refresh */ }
  };
  $('#simStation').addEventListener('change', render);
  render();
  setInterval(render, 4000);
})();
