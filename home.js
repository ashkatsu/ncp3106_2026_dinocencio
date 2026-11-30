/* Public home: live numbers from public_stats.php and the sorting game. */
(() => {
  const $ = s => document.querySelector(s);
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const CATS = { bio: ['Biodegradable', '#5f9a3a'], non: ['Non-biodegradable', '#6b7479'], rec: ['Recyclable', '#2c74b3'] };
  const DEP = { accepted: ['Accepted', 'ok'], wrong: ['Wrong bin', 'bad'], blocked: ['Bin full', 'warn'] };

  /* replay intro */
  const rp = $('#replay');
  if (rp) rp.addEventListener('click', e => { e.preventDefault(); try { sessionStorage.removeItem('segbinIntro'); } catch (x) {} location.reload(); });

  /* ---------- live numbers ---------- */
  const count = (el, to) => {
    const from = +el.dataset.v || 0; el.dataset.v = to;
    if (from === to) { el.textContent = to; return; }
    const t0 = performance.now();
    const step = t => { const k = Math.min(1, (t - t0) / 800); el.textContent = Math.round(from + (to - from) * (1 - Math.pow(1 - k, 3))); if (k < 1) requestAnimationFrame(step); };
    requestAnimationFrame(step);
  };

  const render = d => {
    count($('#tItems'), d.totals.items); count($('#tStudents'), d.totals.students);
    count($('#tPoints'), d.totals.points); count($('#tFull'), d.totals.full);
    $('#tFullBox').classList.toggle('red', d.totals.full > 0);

    const max = Math.max(1, ...d.week.map(w => w.n));
    $('#wk').innerHTML = d.week.map((w, i) => `<div class="col${w.today ? ' today' : ''}"><span class="v">${w.n}</span><div class="track"><i style="--h:${Math.round(w.n / max * 100)};animation-delay:${i * 60}ms"></i></div><small>${esc(w.label)}</small></div>`).join('');

    $('#binsNote').textContent = '';
    $('#binsBox').innerHTML = '<div class="bins3">' + Object.entries(CATS).map(([k, c]) =>
      `<div class="bin-line" style="--c:${c[1]}"><b>${c[0]}<small>${d.full[k] ? 'Reported full. Waiting to be emptied.' : 'Accepting deposits'}</small></b><span class="pill ${d.full[k] ? 'bad' : 'ok'}">${d.full[k] ? 'Full' : 'Not full'}</span></div>`).join('') + '</div>';

    $('#board').innerHTML = d.board.length
      ? d.board.map((b, i) => `<li><span class="medal ${i < 3 ? 'g' + (i + 1) : ''}">${i + 1}</span><span class="grow">${esc(b.name)}<br><small>${b.items} items sorted right</small></span><em>${b.pts} pts</em></li>`).join('')
      : '<li><span class="grow empty">No students yet. Be the first!</span></li>';

    $('#recent').innerHTML = d.recent.length
      ? d.recent.slice(0, 6).map(r => `<li><span class="grow">${esc(r.name)} &middot; ${esc(r.item)}<br><small>${esc(r.at)}</small></span><span class="pill ${DEP[r.status] ? DEP[r.status][1] : ''}">${DEP[r.status] ? DEP[r.status][0] : esc(r.status)}</span></li>`).join('')
      : '<li><span class="grow empty">Nothing yet. Drop the first item!</span></li>';
  };

  const offline = () => {
    $('#binsNote').textContent = 'Live data is offline';
    $('#binsBox').innerHTML = '<p class="empty">Open this page from <b>http://localhost/ncp3106_2026_dinocencio/</b> with Apache and MySQL running to see live numbers.</p>';
    $('#board').innerHTML = '<li><span class="grow empty">No data yet.</span></li>';
    $('#recent').innerHTML = '<li><span class="grow empty">No data yet.</span></li>';
    $('#wk').innerHTML = [...'MTWTFSS'].map(d => `<div class="col"><span class="v">0</span><div class="track"><i style="--h:0"></i></div><small>${d}</small></div>`).join('');
  };

  const load = async () => {
    try {
      const r = await fetch('public_stats.php', { cache: 'no-store' });
      const d = await r.json();
      if (!d.ok) throw 0;
      render(d);
    } catch (e) { if (!$('#wk').children.length) offline(); }
  };
  load(); setInterval(load, 8000);

  /* ---------- sorting game ---------- */
  const ITEMS = [
    ['Banana peel', 'bio', 'Food scraps break down naturally.'], ['Plastic bottle', 'rec', 'Clean plastic can be processed into new products.'],
    ['Snack wrapper', 'non', 'Mixed-material wrappers cannot be recycled or composted.'], ['Cardboard box', 'rec', 'Paper and cardboard are recyclable.'],
    ['Apple core', 'bio', 'Fruit waste is biodegradable.'], ['Aluminum can', 'rec', 'Metal cans are recyclable.'],
    ['Used tissue', 'non', 'Used tissue is residual waste.'], ['Vegetable trimmings', 'bio', 'Plant scraps are biodegradable.'],
    ['Styrofoam cup', 'non', 'Styrofoam is residual waste.'], ['Dry leaves', 'bio', 'Dry leaves decompose naturally.'],
    ['Old newspaper', 'rec', 'Paper is recyclable.'],
  ];
  if (window.SEGBIN_ITEMS) window.SEGBIN_ITEMS.forEach(r => ITEMS.push([r[0], r[1], r[2]]));
  const PTS = { bio: 5, non: 3, rec: 10 };
  let cur = null, last = -1, score = 0, streak = 0, best = 0, locked = false;
  try { best = +localStorage.getItem('segbinBest') || 0; } catch (e) {}
  const set = () => { $('#gScore').textContent = score; $('#gStreak').textContent = streak; $('#gBest').textContent = best; };
  const next = () => {
    let i; do { i = Math.floor(Math.random() * ITEMS.length); } while (i === last); last = i; cur = ITEMS[i];
    $('#gItem').textContent = cur[0]; const w = $('#gWhy'); w.className = 'why'; w.textContent = 'Which bin does it go in?'; locked = false;
  };
  $('#gBins').addEventListener('click', e => {
    const b = e.target.closest('.bin'); if (!b || locked) return; locked = true;
    const ok = b.dataset.type === cur[1], w = $('#gWhy');
    b.classList.remove('ok', 'no'); void b.offsetWidth; b.classList.add(ok ? 'ok' : 'no');
    if (ok) { score += PTS[cur[1]]; streak++; if (streak > best) { best = streak; try { localStorage.setItem('segbinBest', best); } catch (x) {} } w.className = 'why ok'; w.textContent = `Correct! +${PTS[cur[1]]} points. ${cur[2]}`; }
    else { streak = 0; w.className = 'why no'; w.textContent = `Not quite. ${cur[0]} goes in ${CATS[cur[1]][0]}. ${cur[2]}`; }
    set(); setTimeout(next, ok ? 1100 : 2200);
  });
  set(); next();
})();
