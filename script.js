const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];

/* ---------- Nav ---------- */
const nav = $('#nav'), burger = $('#burger'), links = $('#links');
addEventListener('scroll', () => nav.classList.toggle('scrolled', scrollY > 8), { passive: true });
burger.addEventListener('click', () => {
  const open = links.classList.toggle('open');
  burger.setAttribute('aria-expanded', open);
  burger.innerHTML = open ? '&#10005;' : '&#9776;';
});
links.addEventListener('click', e => { if (e.target.closest('a')) links.classList.remove('open'); });

/* Highlight the section in view (pages that have sections) */
const sections = $$('main section[id]');
if (sections.length) {
  const io = new IntersectionObserver(entries => {
    entries.forEach(en => {
      if (!en.isIntersecting) return;
      $$('.links a:not(.cta)').forEach(a => a.classList.toggle('active', a.getAttribute('href') === '#' + en.target.id));
    });
  }, { rootMargin: '-45% 0px -50% 0px' });
  sections.forEach(s => io.observe(s));
}

/* ---------- Sorter + rewards (home page) ---------- */
if ($('#sorter')) {
  const items = [
    ['Banana peel', 'bio', 'Food scraps break down naturally.'],
    ['Plastic bottle', 'rec', 'Clean plastic can be processed into new products.'],
    ['Snack wrapper', 'non', 'Mixed-material wrappers cannot be recycled or composted.'],
    ['Cardboard box', 'rec', 'Paper and cardboard are recyclable.'],
    ['Apple core', 'bio', 'Fruit waste is biodegradable.'],
    ['Aluminum can', 'rec', 'Metal cans are recyclable.'],
    ['Used tissue', 'non', 'Used tissue is residual waste.'],
    ['Vegetable trimmings', 'bio', 'Plant scraps are biodegradable.']
  ];
  const names = { bio: 'Biodegradable', non: 'Non-biodegradable', rec: 'Recyclable' };
  const pointsFor = { bio: 5, non: 3, rec: 10 };
  const nameEl = $('#itemName'), fb = $('#feedback');
  let total = 0, shown = 0, current = 0, locked = false;

  const animateCount = (el, from, to) => {
    const t0 = performance.now();
    const step = t => {
      const p = Math.min((t - t0) / 500, 1);
      el.textContent = Math.round(from + (to - from) * p);
      if (p < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  };

  const updateRewards = () => {
    $$('.reward').forEach(r => {
      const cost = +r.dataset.cost, pct = Math.min(total / cost, 1) * 100;
      $('.meter span', r).style.width = pct + '%';
      r.classList.toggle('ready', total >= cost);
      $('.status', r).textContent = total >= cost ? 'Ready to claim' : (cost - total) + ' more points to go';
    });
  };

  const nextItem = () => {
    let n; do { n = Math.floor(Math.random() * items.length); } while (n === current && items.length > 1);
    current = n;
    nameEl.textContent = items[n][0];
    nameEl.classList.remove('swap'); void nameEl.offsetWidth; nameEl.classList.add('swap');
  };

  $$('.bin').forEach(btn => btn.addEventListener('click', () => {
    if (locked) return;
    const [name, type, why] = items[current];
    const ok = btn.dataset.type === type;
    btn.classList.remove('ok', 'no'); void btn.offsetWidth;
    btn.classList.add(ok ? 'ok' : 'no');
    if (ok) {
      locked = true;
      total += pointsFor[type];
      fb.className = 'feedback ok';
      fb.textContent = `Correct. ${why} +${pointsFor[type]} points.`;
      animateCount($('#pts'), shown, total); animateCount($('#pts2'), shown, total);
      shown = total; updateRewards();
      setTimeout(() => { nextItem(); fb.className = 'feedback'; fb.textContent = 'Choose a bin below.'; locked = false; }, 1700);
    } else {
      fb.className = 'feedback no';
      fb.textContent = `Not quite. ${name} doesn't go in ${names[btn.dataset.type]}. Try another bin.`;
    }
  }));

  nextItem(); updateRewards();
}

/* ---------- Login page ---------- */
if ($('#loginForm')) {
  const tabs = { login: [$('#tabLogin'), $('#loginForm')], reg: [$('#tabReg'), $('#regForm')] };
  const note = $('#note');
  const show = key => {
    Object.entries(tabs).forEach(([k, [t, f]]) => { t.setAttribute('aria-selected', k === key); f.hidden = k !== key; });
    note.hidden = true;
  };
  tabs.login[0].onclick = () => show('login');
  tabs.reg[0].onclick = () => show('reg');
  if (location.hash === '#register') show('reg');

  $$('[data-show]').forEach(b => b.addEventListener('click', () => {
    const i = $('#' + b.dataset.show), hide = i.type === 'text';
    i.type = hide ? 'password' : 'text'; b.textContent = hide ? 'Show' : 'Hide';
  }));

  /* activation code field: capitals, digits and dashes only */
  $('#rr').addEventListener('input', e => { e.target.value = e.target.value.toUpperCase().replace(/[^A-Z0-9-]/g, ''); });

  const check = (input, msg) => {
    const f = input.closest('.field'), bad = !!msg;
    f.classList.toggle('bad', bad); $('.err', f).textContent = msg || '';
    return !bad;
  };
  const emailOk = v => /^\S+@\S+\.\S+$/.test(v);

  const send = async payload => {
    if (location.protocol === 'file:') {
      return {
        ok: false,
        message: 'Open the site through XAMPP at http://localhost/ncp3106_2026_dinocencio/login.html.'
      };
    }

    try {
      const r = await fetch('auth.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
      if (!r.ok) throw new Error(`Authentication request failed with status ${r.status}.`);
      return await r.json();
    } catch {
      return { ok: false, message: 'Cannot reach the authentication service. Make sure Apache and MySQL are running and that you ran segbin_update.sql, then open http://localhost/ncp3106_2026_dinocencio/login.html.' };
    }
  };

  const showNote = (msg, bad) => { note.textContent = msg; note.classList.toggle('bad', !!bad); note.hidden = false; };

  const handle = (form, rules, build, done) => form.addEventListener('submit', async e => {
    e.preventDefault();
    const results = rules.map(([el, fn]) => check($(el), fn($(el).value.trim())));
    if (!results.every(Boolean)) { note.hidden = true; return; }
    const btn = $('button[type="submit"]', form);
    btn.disabled = true;
    const res = await send(build());
    btn.disabled = false;
    showNote(res.message, !res.ok);
    if (res.ok && res.redirect) setTimeout(() => { location.href = res.redirect; }, 800);
    if (res.ok && done) done(res);
  });

  handle($('#loginForm'), [
    ['#lid', v => (/^[0-9A-Za-z:-]{4,32}$/.test(v) || emailOk(v)) ? '' : 'Enter your email or RFID number.'],
    ['#lpw', v => v ? '' : 'Enter your password.']
  ], () => ({ action: 'login', id: $('#lid').value.trim(), password: $('#lpw').value }));

  handle($('#regForm'), [
    ['#rn', v => v.length >= 2 ? '' : 'Enter your full name.'],
    ['#rr', v => v.replace(/-/g, '').length === 12 ? '' : 'Enter the 12-character activation code from your administrator.'],
    ['#re', v => emailOk(v) ? '' : 'Enter a valid email address.'],
    ['#rp', v => v.length >= 8 ? '' : 'Use at least 8 characters.']
  ], () => ({ action: 'register', name: $('#rn').value.trim(), code: $('#rr').value.trim(), email: $('#re').value.trim(), password: $('#rp').value }),
  /* after registering, jump to the Log in tab with the email filled in */
  res => setTimeout(() => {
    const id = $('#re').value.trim();
    $('#regForm').reset();
    show('login'); $('#lid').value = id;
    showNote(res.message, false);
  }, 1200));
}
