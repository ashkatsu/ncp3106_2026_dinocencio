/* Intro timeline. Plays once per visit (sessionStorage). Skip button, Esc or Space skips it. */
(() => {
  const root = document.documentElement;
  const el = document.getElementById('intro');
  const done = () => { try { sessionStorage.setItem('segbinIntro', '1'); } catch (e) {} };
  if (!el || !root.classList.contains('intro-on')) return;

  const $ = s => el.querySelector(s);
  const app = document.querySelector('.app');
  const [lg, st, iris, eyelid, smile, lid, drop, badge, sq, lensring] =
    ['#lg', '#istage', '#iris', '#eyelid', '#smile', '#lid', '#drop', '#badge', '#sq', '#lensring'].map($);
  const [beam, conv, lock, ledring, chip, plus, slow, cap, grid] =
    ['#beam', '#conv', '#lock', '#ledring', '#chip', '#plus', '#slow', '#introCap', '.grid'].map($);

  const timers = [];
  const at = (ms, fn) => timers.push(setTimeout(fn, ms));
  let over = false;
  const A = (node, kf, o = {}) => node.animate(kf, Object.assign({ fill: 'both', easing: 'ease' }, o));
  const mid = node => { const r = node.getBoundingClientRect(); return [r.left + r.width / 2, r.top + r.height / 2, r]; };
  const put = (node, x, y) => { node.style.left = x + 'px'; node.style.top = y + 'px'; };
  const say = t => { cap.classList.remove('show'); void cap.offsetWidth; cap.textContent = t; if (t) cap.classList.add('show'); };
  const look = (x, y, ms = 300) => A(iris, [{ transform: `translate(${x}px, ${y}px)` }], { duration: ms });
  const blink = () => A(eyelid, [{ transform: 'scaleY(0)' }, { transform: 'scaleY(1)', offset: .45 }, { transform: 'scaleY(0)' }], { duration: 280 });
  const T0 = 'translate(-50%, -50%)';

  let L = [0, 0], BIN = null;

  const finish = fast => {
    if (over) return; over = true;
    timers.forEach(clearTimeout); done();
    app.classList.add('pop');
    root.classList.remove('intro-on');
    if (fast) { el.remove(); return; }
    el.classList.add('reveal');
    setTimeout(() => el.remove(), 900);
  };

  /* 0.0 s: the logo pops up and wakes */
  say("Hi, I'm SSegBin.");
  A(lg, [{ transform: 'scale(.6)', opacity: 0 }, { transform: 'scale(1.06)', opacity: 1, offset: .7 }, { transform: 'scale(1)', opacity: 1 }], { duration: 800, easing: 'cubic-bezier(.2,.9,.3,1)' });
  at(850, () => {
    L = mid($('#lensring')); BIN = mid(sq);
    /* the camera looks around */
    A(iris, [
      { transform: 'translate(0,0)' }, { transform: 'translate(-13px,-3px)', offset: .2 }, { transform: 'translate(13px,-3px)', offset: .45 },
      { transform: 'translate(0,-11px)', offset: .65 }, { transform: 'translate(0,9px)', offset: .82 }, { transform: 'translate(0,0)' }
    ], { duration: 1600, easing: 'ease-in-out' });
  });
  at(2500, blink);

  /* 2.6 s: scan sweeps the screen and converges on the lens */
  at(2650, () => {
    say('Scanning…');
    A(grid, [{ opacity: 0 }, { opacity: 1 }], { duration: 500 });
    A(beam, [{ top: '-160px', opacity: 1 }, { top: 'calc(100% + 10px)', opacity: 1, offset: .96 }, { top: 'calc(100% + 10px)', opacity: 0 }], { duration: 1300, easing: 'linear' });
  });
  at(3500, () => {
    L = mid($('#lensring')); put(conv, L[0], L[1]);
    [...conv.children].forEach((r, i) => A(r, [
      { transform: `${T0} scale(1)`, opacity: 0 }, { opacity: .95, offset: .3 }, { transform: `${T0} scale(.1)`, opacity: 0 }
    ], { duration: 1100, delay: i * 220, easing: 'cubic-bezier(.4,0,.6,1)' }));
    at(700, () => A(lensring, [{ fill: '#fff' }, { fill: '#bfeaff' }, { fill: '#fff' }], { duration: 500 }));
  });
  at(4250, () => {
    const size = L[2].width * 1.7;
    put(lock, L[0] - size / 2, L[1] - size / 2); lock.style.width = lock.style.height = size + 'px';
    A(lock, [{ transform: 'scale(2.3)', opacity: 0 }, { transform: 'scale(1)', opacity: 1 }], { duration: 450, easing: 'cubic-bezier(.2,.9,.3,1)' });
    A(iris, [{ transform: 'scale(1)' }, { transform: 'scale(1.2)', offset: .3 }, { transform: 'scale(1)', offset: .55 }, { transform: 'scale(1.2)', offset: .8 }, { transform: 'scale(1)' }], { duration: 700, composite: 'add' });
  });

  /* 4.7 s: a bottle shows up, the lens follows it */
  at(4700, () => {
    say('Item detected.');
    A(grid, [{ opacity: 1 }, { opacity: 0 }], { duration: 600 });
    A(drop, [
      { transform: 'translate(190px,-250px) rotate(32deg)', opacity: 0 }, { opacity: 1, offset: .2 },
      { transform: 'translate(-125px,5px) rotate(-14deg)', opacity: 1 }
    ], { duration: 900, easing: 'ease-out' });
    look(-11, -9, 600);
  });
  at(5300, () => A(lock, [{ opacity: 1 }, { opacity: 0 }], { duration: 300 }));
  at(5600, () => {
    const r = drop.getBoundingClientRect();
    chip.style.left = Math.min(r.right + 14, innerWidth - 300) + 'px'; chip.style.top = (r.top + r.height * .3) + 'px';
    A(chip, [{ opacity: 0, transform: 'translateY(10px)' }, { opacity: 1, transform: 'none' }], { duration: 350 });
  });

  /* 5.9 s: lid opens, the bottle lines up over the opening */
  at(5900, () => {
    A(lid, [{ transform: 'rotate(0deg)' }, { transform: 'rotate(-112deg)' }], { duration: 800, easing: 'cubic-bezier(.3,1.4,.5,1)' });
    A(drop, [{ transform: 'translate(-125px,5px) rotate(-14deg)' }, { transform: 'translate(0px,-8px) rotate(0deg)' }], { duration: 600, delay: 350, easing: 'ease-in-out' });
    look(0, -4, 500);
  });
  at(6700, () => A(chip, [{ opacity: 1 }, { opacity: 0 }], { duration: 300 }));

  /* 6.8 s: slow motion fall */
  at(6850, () => {
    say('');
    A(slow, [{ opacity: 0 }, { opacity: .9 }], { duration: 300 });
    A(drop, [{ transform: 'translate(0px,-8px) rotate(0deg)' }, { transform: 'translate(0px,340px) rotate(14deg) scale(.7)' }], { duration: 1500, easing: 'cubic-bezier(.45,0,.85,.55)' });
    look(0, 10, 1400);
  });

  /* 8.3 s: it lands: LED ring, +10, happy camera */
  at(8350, () => {
    BIN = mid($('#body'));
    A(slow, [{ opacity: .9 }, { opacity: 0 }], { duration: 300 });
    A(sq, [{ transform: 'scale(1,1)' }, { transform: 'scale(1.05,.94)', offset: .3 }, { transform: 'scale(.98,1.03)', offset: .6 }, { transform: 'scale(1,1)' }], { duration: 600 });
    put(ledring, BIN[0] - BIN[2].width * .6, BIN[1] - BIN[2].height * .625);
    ledring.style.width = BIN[2].width * 1.2 + 'px'; ledring.style.height = BIN[2].height * 1.25 + 'px';
    A(ledring, [{ opacity: .95, transform: 'scale(1)' }, { opacity: 0, transform: 'scale(1.35)' }], { duration: 900, iterations: 2 });
    A(badge, [{ transform: 'scale(1)' }, { transform: 'scale(1.4)', offset: .4 }, { transform: 'scale(1)' }], { duration: 600 });
    A(smile, [{ transform: 'scaleY(1)' }, { transform: 'scaleY(1.7)' }], { duration: 350 });
    const b = mid(badge); put(plus, b[0], b[1] - 20);
    A(plus, [{ opacity: 0, transform: `${T0} translateY(0)` }, { opacity: 1, offset: .2 }, { opacity: 0, transform: `${T0} translateY(-100px)` }], { duration: 1300 });
    look(0, 0, 300); say('+10 points!');
  });
  at(8750, blink);
  at(8800, () => A(lid, [{ transform: 'rotate(-112deg)' }, { transform: 'rotate(0deg)' }], { duration: 450, easing: 'ease-in' }));

  /* 9.4 s: zoom into the lens, camera flash, SSegBin */
  at(9400, () => {
    say('');
    L = mid($('#lensring'));
    st.style.transformOrigin = L[0] + 'px ' + L[1] + 'px';
    A(st, [{ transform: 'scale(1)' }, { transform: 'scale(70)' }], { duration: 950, easing: 'cubic-bezier(.6,0,.9,.5)' });
  });
  at(10300, () => el.classList.add('go'));
  at(11250, () => finish(false));

  $('#skipIntro').addEventListener('click', e => { e.stopPropagation(); finish(true); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' || e.key === ' ') finish(true); });
})();
