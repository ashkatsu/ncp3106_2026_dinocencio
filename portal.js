/* Segbin app shell: switches views from the sidebar, keeps the clock, refreshes live pages. */
(() => {
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const views = $$('.view');
  const navs = $$('.nv[data-view]');
  const alias = { categories: 'how', monitor: 'monitor' };

  const show = (id, push) => {
    id = alias[id] || id;
    let v = views.find(x => x.id === 'v-' + id) || views[0];
    if (!v) return;
    views.forEach(x => x.classList.toggle('on', x === v));
    const key = v.id.slice(2);
    navs.forEach(n => n.classList.toggle('on', n.dataset.view === key));
    const t = $('#pgTitle'), s = $('#pgSub');
    if (t) t.textContent = v.dataset.title || '';
    if (s) s.textContent = v.dataset.sub || '';
    if (push !== false) history.replaceState(null, '', '#' + key);
    const st = $('.stage'); if (st) st.scrollTop = 0;
    document.dispatchEvent(new CustomEvent('viewchange', { detail: key }));
  };

  navs.forEach(n => n.addEventListener('click', () => show(n.dataset.view)));
  window.addEventListener('hashchange', () => show(location.hash.slice(1), false));
  show(location.hash.slice(1), false);
  window.segbinShow = show;

  /* clock chip */
  const clock = $('#clock');
  const tick = () => { if (clock) clock.textContent = new Date().toLocaleString('en-PH', { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }); };
  tick(); setInterval(tick, 30000);

  /* admin page: reload every 20 s, but not while someone is using a form control */
  if (document.body.dataset.refresh) {
    setInterval(() => {
      const a = document.activeElement;
      if (a && /^(SELECT|INPUT|TEXTAREA)$/.test(a.tagName)) return;
      if (document.querySelector('details[open]')) return;   /* an open decision form (full-bin reports) */
      location.reload();
    }, +document.body.dataset.refresh * 1000);
  }

  /* remove ?msg= / ?err= from the address bar after showing the toast */
  if (/[?&](msg|err)=/.test(location.search)) history.replaceState(null, '', location.pathname + location.hash);
})();
