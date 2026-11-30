/* Item guide: the camera's brand list plus a little "scan, lid opens, drop in" demo.
   Needs catalog.js (window.SEGBIN_ITEMS) and a #guide container. */
(function () {
  const root = document.getElementById('guide'); if (!root || !window.SEGBIN_ITEMS) return;
  const D = window.SEGBIN_ITEMS, $ = s => root.querySelector(s);
  const CAT = { bio: { n: 'Biodegradable', c: '#5f9a3a', l: '#7fd256', p: 5 }, non: { n: 'Non-biodegradable', c: '#6b7479', l: '#aab3b8', p: 3 }, rec: { n: 'Recyclable', c: '#2c74b3', l: '#3d9bff', p: 10 } };
  const esc = s => String(s).replace(/[&<>"]/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[m]));
  let flt = 'all', q = '', busy = false;

  function list() {
    const rows = D.filter(r => (flt === 'all' || r[1] === flt) && (!q || (r[3] + ' ' + r[4]).toLowerCase().includes(q)));
    $('.count').textContent = rows.length + ' of ' + D.length + ' items';
    $('.list').innerHTML = rows.map(r => `<button type="button" class="it ${r[1]}" data-i="${D.indexOf(r)}"><b>${esc(r[3])}</b><small>${esc(r[4])} &middot; ${CAT[r[1]].n}</small></button>`).join('') || '<p class="hint">No match.</p>';
  }
  $('.bar').addEventListener('click', e => { const b = e.target.closest('.fl'); if (!b) return; flt = b.dataset.f; root.querySelectorAll('.fl').forEach(x => x.classList.toggle('on', x === b)); list(); });
  $('.bar input').addEventListener('input', e => { q = e.target.value.trim().toLowerCase(); list(); });
  $('.list').addEventListener('click', e => { const b = e.target.closest('.it'); if (b) play(+b.dataset.i); });

  const wait = ms => new Promise(r => setTimeout(r, ms));
  const an = (el, kf, o) => el.animate(kf, Object.assign({ fill: 'forwards', easing: 'ease-in-out' }, o)).finished;

  async function play(i) {
    if (busy) return; busy = true;
    const r = D[i], c = CAT[r[1]], $$ = s => root.querySelector(s);
    const body = $$('#dBody'), lid = $$('#dLid'), scan = $$('#dScan'), eye = $$('#dEye'), drop = $$('#dDrop'), pts = $$('#dPts'), item = $$('#dItem');
    body.style.fill = c.c; lid.style.fill = c.l;
    $$('.demo .lbl').textContent = r[3]; $$('.demo .msg').textContent = 'Camera is looking at the ' + r[4] + ' item...';
    [scan, drop, pts].forEach(x => { x.getAnimations().forEach(a => a.cancel()); x.style.opacity = 0; });
    lid.getAnimations().forEach(a => a.cancel());
    item.textContent = r[4]; item.style.opacity = 1;
    await an(item, [{ transform: 'translate(0,-40px)', opacity: 0 }, { transform: 'translate(0,0)', opacity: 1 }], { duration: 350 });
    scan.style.opacity = 1;
    await an(scan, [{ transform: 'translate(0,-34px)' }, { transform: 'translate(0,34px)' }, { transform: 'translate(0,-34px)' }], { duration: 1000 });
    an(eye, [{ r: 10 }, { r: 15 }, { r: 10 }], { duration: 500 });
    $$('.demo .msg').textContent = 'Recognised: ' + r[3] + ' = ' + c.n + '. Opening the ' + c.n + ' bin.';
    scan.style.opacity = 0;
    await an(lid, [{ transform: 'rotate(0deg)' }, { transform: 'rotate(-62deg)' }], { duration: 450 });
    drop.style.fill = c.l; drop.style.opacity = 1;
    await an(drop, [{ transform: 'translate(0,-70px)', opacity: 1 }, { transform: 'translate(0,42px)', opacity: 1 }, { transform: 'translate(0,60px)', opacity: 0 }], { duration: 700, easing: 'ease-in' });
    await an(lid, [{ transform: 'rotate(-62deg)' }, { transform: 'rotate(0deg)' }], { duration: 400 });
    pts.textContent = '+' + c.p + ' points'; pts.setAttribute('fill', c.l);
    $$('.demo .msg').textContent = 'Dropped in the right bin. Your account gets +' + c.p + ' points and the website updates.';
    await an(pts, [{ transform: 'translate(0,10px)', opacity: 0 }, { transform: 'translate(0,-8px)', opacity: 1 }], { duration: 500 });
    item.style.opacity = 0; busy = false;
  }
  list(); setTimeout(() => D.length && play(Math.floor(Math.random() * D.length)), 600);
})();
