(function () {
  /* Navigation */
  const views = document.querySelectorAll('.view');
  const navBtns = document.querySelectorAll('.nav-tabs .nv, [data-view]');
  const pgTitle = document.getElementById('pgTitle');
  const pgSub = document.getElementById('pgSub');

  window.segbinShow = function (viewName) {
    const targetId = viewName.startsWith('v-') ? viewName : 'v-' + viewName;
    const targetEl = document.getElementById(targetId);
    if (!targetEl) return;

    views.forEach((v) => v.classList.toggle('on', v.id === targetId));
    navBtns.forEach((btn) => {
      const btnTarget = btn.getAttribute('data-view');
      btn.classList.toggle('on', btnTarget === viewName || 'v-' + btnTarget === targetId);
    });

    if (pgTitle && targetEl.dataset.title) pgTitle.textContent = targetEl.dataset.title;
    if (pgSub && targetEl.dataset.sub) pgSub.textContent = targetEl.dataset.sub;
  };

  navBtns.forEach((btn) => {
    btn.addEventListener('click', () => {
      const viewName = btn.getAttribute('data-view');
      if (viewName) window.segbinShow(viewName);
    });
  });

  /* Clock */
  const clockEl = document.getElementById('clock');
  function updateClock() {
    if (!clockEl) return;
    clockEl.textContent = new Date().toLocaleTimeString([], {
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit'
    });
  }
  updateClock();
  setInterval(updateClock, 1000);

  /* Sorting Game (Practice + 45s Rush) */
  const gameItems = [
    { name: 'Banana peel', type: 'bio', pts: 5, why: 'Fruit scraps break down naturally in the Biodegradable bin.' },
    { name: 'PET plastic water bottle', type: 'rec', pts: 10, why: 'Clean plastic bottles are sorted into Recyclable.' },
    { name: 'Foil chip wrapper', type: 'non', pts: 3, why: 'Multi-layer snack wrappers go in Non-biodegradable.' },
    { name: 'Aluminum soda can', type: 'rec', pts: 10, why: 'Metal cans can be melted down and reused.' },
    { name: 'Apple core', type: 'bio', pts: 5, why: 'Organic food leftovers belong in Biodegradable.' },
    { name: 'Used paper tissue', type: 'non', pts: 3, why: 'Soiled tissues cannot be recycled and go in Non-biodegradable.' },
    { name: 'Corrugated cardboard box', type: 'rec', pts: 10, why: 'Dry cardboard and paper are Recyclable.' },
    { name: 'Styrofoam takeout cup', type: 'non', pts: 3, why: 'Expanded polystyrene is residual Non-biodegradable waste.' },
    { name: 'Dry fallen leaves', type: 'bio', pts: 5, why: 'Yard and plant trimmings compost in Biodegradable.' },
    { name: 'Old newspaper', type: 'rec', pts: 10, why: 'Clean newsprint is sorted into Recyclable.' }
  ];

  let mode = 'practice';
  let score = 0;
  let streak = 0;
  let best = Number(localStorage.getItem('segbinGameBest') || 0);
  let rushBest = Number(localStorage.getItem('segbinRushBest') || 0);
  let timeLeft = 45;
  let timerId = null;
  let rushEnded = false;
  let currentIdx = 0;
  let locked = false;

  const gScore = document.getElementById('gScore');
  const gStreak = document.getElementById('gStreak');
  const gBest = document.getElementById('gBest');
  const gTimerBox = document.getElementById('gTimerBox');
  const gTime = document.getElementById('gTime');
  const gRushBar = document.getElementById('gRushBar');
  const gRushFill = document.getElementById('gRushFill');
  const gTag = document.getElementById('gTag');
  const gCard = document.getElementById('gCard');
  const gItem = document.getElementById('gItem');
  const gWhy = document.getElementById('gWhy');
  const gBins = document.getElementById('gBins');
  const gReset = document.getElementById('gReset');
  const modeBtns = document.querySelectorAll('.mode-btn');

  function renderGameStats() {
    if (gScore) gScore.textContent = score;
    if (gStreak) gStreak.textContent = streak;
    if (gBest) gBest.textContent = mode === 'rush' ? rushBest : best;
    if (gTime) gTime.textContent = timeLeft + 's';
    if (gTimerBox) gTimerBox.classList.toggle('low', mode === 'rush' && timeLeft <= 10);
    if (gRushFill) {
      gRushFill.style.width = Math.max(0, (timeLeft / 45) * 100) + '%';
      gRushFill.style.background = timeLeft <= 10 ? '#d94848' : '#3dbb74';
    }
  }

  function nextGameItem() {
    if (rushEnded) return;
    locked = false;
    let next = Math.floor(Math.random() * gameItems.length);
    if (next === currentIdx && gameItems.length > 1) next = (next + 1) % gameItems.length;
    currentIdx = next;
    if (gCard) gCard.classList.remove('ok', 'bad');
    if (gItem) gItem.textContent = gameItems[currentIdx].name;
    if (gWhy) {
      gWhy.textContent = 'Which bin does it go in?';
      gWhy.style.color = '';
    }
  }

  function stopRushTimer() {
    if (timerId) {
      clearInterval(timerId);
      timerId = null;
    }
  }

  function endRush() {
    stopRushTimer();
    rushEnded = true;
    locked = true;
    if (score > rushBest) {
      rushBest = score;
      localStorage.setItem('segbinRushBest', String(rushBest));
    }
    renderGameStats();
    if (gTag) gTag.textContent = 'Time is up!';
    if (gItem) gItem.textContent = `Final Score: ${score} pts`;
    if (gWhy) {
      gWhy.textContent = `45s Rush Best: ${rushBest} pts — Click Restart to play again.`;
      gWhy.style.color = '#0f3d2e';
    }
  }

  function startGame(newMode) {
    if (newMode) mode = newMode;
    stopRushTimer();
    score = 0;
    streak = 0;
    timeLeft = 45;
    rushEnded = false;
    locked = false;

    modeBtns.forEach((b) => b.classList.toggle('on', b.getAttribute('data-mode') === mode));
    if (gTimerBox) gTimerBox.style.display = mode === 'rush' ? '' : 'none';
    if (gRushBar) gRushBar.style.display = mode === 'rush' ? '' : 'none';
    if (gTag) gTag.textContent = mode === 'rush' ? '45s Rush • Fast sort!' : 'Incoming item';

    renderGameStats();
    nextGameItem();

    if (mode === 'rush') {
      timerId = setInterval(() => {
        timeLeft -= 1;
        renderGameStats();
        if (timeLeft <= 0) endRush();
      }, 1000);
    }
  }

  function handleBinChoice(chosen) {
    if (locked || rushEnded) return;
    locked = true;
    const item = gameItems[currentIdx];

    if (chosen === item.type) {
      score += item.pts;
      streak += 1;
      if (mode === 'practice' && streak > best) {
        best = streak;
        localStorage.setItem('segbinGameBest', String(best));
      }
      if (mode === 'rush' && score > rushBest) {
        rushBest = score;
        localStorage.setItem('segbinRushBest', String(rushBest));
      }
      if (gCard) {
        gCard.classList.remove('bad');
        gCard.classList.add('ok');
      }
      if (gWhy) {
        gWhy.textContent = `Correct! +${item.pts} pts — ${item.why}`;
        gWhy.style.color = '#1e8a4c';
      }
    } else {
      streak = 0;
      if (gCard) {
        gCard.classList.remove('ok');
        gCard.classList.add('bad');
      }
      if (gWhy) {
        gWhy.textContent = `Wrong bin (0 pts). ${item.why}`;
        gWhy.style.color = '#c93b3b';
      }
    }

    renderGameStats();
    setTimeout(nextGameItem, mode === 'rush' ? 450 : 1200);
  }

  modeBtns.forEach((btn) => {
    btn.addEventListener('click', () => startGame(btn.getAttribute('data-mode')));
  });

  if (gBins) {
    gBins.querySelectorAll('.bin').forEach((btn) => {
      btn.addEventListener('click', () => handleBinChoice(btn.getAttribute('data-type')));
    });
  }

  if (gReset) {
    gReset.addEventListener('click', () => startGame(mode));
  }

  document.addEventListener('keydown', (e) => {
    const tryView = document.getElementById('v-try');
    if (!tryView || !tryView.classList.contains('on')) return;
    if (e.key === '1') handleBinChoice('bio');
    if (e.key === '2') handleBinChoice('non');
    if (e.key === '3') handleBinChoice('rec');
  });

  renderGameStats();

  /* Mascot */
  const stage = document.getElementById('mascotStage');
  const pupil = document.getElementById('botPupil');
  const glint = document.getElementById('botGlint');
  const tip = document.getElementById('mascotTip');

  if (stage && pupil) {
    const tips = [
      'Camera online • Tap me',
      'Bottles = +10 EcoPoints!',
      'Tap RFID before dropping',
      'Food scraps go in Bio (+5)'
    ];
    let tipIdx = 0;

    document.addEventListener('mousemove', (e) => {
      const rect = stage.getBoundingClientRect();
      if (!rect.width) return;
      const cx = rect.left + rect.width / 2;
      const cy = rect.top + rect.height / 2;
      const angle = Math.atan2(e.clientY - cy, e.clientX - cx);
      const dist = Math.min(5, Math.hypot(e.clientX - cx, e.clientY - cy) / 40);
      const dx = Math.cos(angle) * dist;
      const dy = Math.sin(angle) * dist;

      pupil.setAttribute('cx', (110 + dx).toFixed(1));
      pupil.setAttribute('cy', (128 + dy).toFixed(1));
      if (glint) {
        glint.setAttribute('cx', (105 + dx).toFixed(1));
        glint.setAttribute('cy', (123 + dy).toFixed(1));
      }
    });

    stage.addEventListener('click', () => {
      stage.classList.add('wave');
      tipIdx = (tipIdx + 1) % tips.length;
      if (tip) tip.textContent = tips[tipIdx];
      setTimeout(() => stage.classList.remove('wave'), 650);
    });
  }
})();