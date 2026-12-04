// Dra nedåt för att ladda om sidan.
// Hemskärmsappar på iOS saknar omladdningsknapp och har ingen inbyggd
// "pull to refresh", så det här är enda sättet att starta om en app som hängt sig.
(() => {
  'use strict';

  const START = 12;      // px innan en dragning räknas som "pull"
  const THRESHOLD = 70;  // px (efter motstånd) som krävs för att ladda om
  const MAX = 110;
  const RESIST = 0.5;

  const ind = document.createElement('div');
  ind.className = 'ptr';
  ind.innerHTML = '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor"'
    + ' stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">'
    + '<path d="M20 12a8 8 0 1 1-2.34-5.66"/><path d="M20 4v5h-5"/></svg>';
  document.body.append(ind);
  const icon = ind.firstChild;

  let active = false, pulling = false, reloading = false;
  let startX = 0, startY = 0, dist = 0, lastPull = 0;

  function render() {
    ind.style.transform = `translateY(${dist - 60}px)`;
    ind.style.opacity = String(Math.min(1, dist / THRESHOLD));
    icon.style.transform = `rotate(${Math.min(1, dist / THRESHOLD) * 270}deg)`;
    ind.classList.toggle('ready', dist >= THRESHOLD);
  }

  function reset() {
    active = pulling = false;
    dist = 0;
    ind.classList.remove('dragging', 'ready');
    ind.style.transform = '';
    ind.style.opacity = '';
    icon.style.transform = '';
  }

  document.addEventListener('touchstart', e => {
    if (reloading) return;
    if (e.touches.length !== 1) { reset(); return; }
    active = true;
    pulling = false;
    startX = e.touches[0].clientX;
    startY = e.touches[0].clientY;
  }, { passive: true });

  document.addEventListener('touchmove', e => {
    if (!active) return;
    if (e.touches.length !== 1) { reset(); return; }
    const dx = e.touches[0].clientX - startX;
    const dy = e.touches[0].clientY - startY;
    if (!pulling) {
      if (dy > START && dy > Math.abs(dx) * 1.5) {
        pulling = true;
        ind.classList.add('dragging');
      } else if (Math.abs(dx) > START || dy < -START) {
        active = false; // sidledes svep (byt kamera) eller uppåt – inte vår sak
        return;
      } else {
        return;
      }
    }
    dist = Math.min(MAX, Math.max(0, dy - START) * RESIST);
    render();
  }, { passive: true });

  document.addEventListener('touchend', () => {
    if (!active) return;
    if (pulling) lastPull = Date.now();
    if (pulling && dist >= THRESHOLD) {
      reloading = true;
      ind.classList.remove('dragging');
      ind.classList.add('loading');
      dist = THRESHOLD;
      render();
      setTimeout(() => location.reload(), 150);
      return;
    }
    reset();
  }, { passive: true });

  document.addEventListener('touchcancel', reset, { passive: true });

  // En dragning ska inte också räknas som tryck (öppna/stäng helskärm)
  document.addEventListener('click', e => {
    if (Date.now() - lastPull < 500) {
      e.stopPropagation();
      e.preventDefault();
    }
  }, true);
})();
