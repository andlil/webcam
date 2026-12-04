// Dra nedåt för att ladda om sidan.
// Hemskärmsappar på iOS saknar omladdningsknapp och har ingen inbyggd
// "pull to refresh", så det här är enda sättet att starta om en app som hängt sig.
//
// Sidan scrollar aldrig, så alla enfingersdragningar tas om hand här
// (preventDefault). Annars tar iOS över gesten och vi får inga touchmove.
(() => {
  'use strict';

  const START = 10;      // px innan en dragning räknas som "pull"
  const THRESHOLD = 80;  // px (efter motstånd) som krävs för att ladda om
  const MAX = 130;
  const RESIST = 0.55;

  const ind = document.createElement('div');
  ind.className = 'ptr';
  ind.innerHTML = '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor"'
    + ' stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">'
    + '<path d="M20 12a8 8 0 1 1-2.34-5.66"/><path d="M20 4v5h-5"/></svg>';
  document.body.append(ind);
  const icon = ind.firstChild;

  let active = false, pulling = false, reloading = false;
  let startX = 0, startY = 0, dist = 0, lastPull = 0;
  let moved = [];

  // Det som ska följa med fingret: helskärmsrutan om en sådan är öppen, annars allt innehåll
  function targets() {
    const full = document.querySelector('.tile.full');
    return full ? [full] : [...document.querySelectorAll('body > :not(.ptr):not(script)')];
  }

  function render(animate) {
    const p = Math.min(1, dist / THRESHOLD);
    for (const el of moved) {
      el.style.transition = animate ? 'transform .25s ease' : 'none';
      el.style.transform = dist ? `translateY(${dist}px)` : '';
    }
    ind.style.transition = animate ? 'transform .25s ease, opacity .25s ease' : 'none';
    // Pilen ligger mitt i luckan som öppnas ovanför innehållet
    ind.style.transform = `translateY(${Math.max(dist / 2 - 20, -60)}px)`;
    ind.style.opacity = String(p);
    icon.style.transform = `rotate(${p * 270}deg)`;
    ind.classList.toggle('ready', dist >= THRESHOLD);
  }

  function reset() {
    active = pulling = false;
    if (dist) {
      dist = 0;
      render(true);
    }
    moved = [];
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
    if (e.touches.length !== 1) { reset(); return; } // nyp/zoom med två fingrar: släpp igenom
    if (e.cancelable) e.preventDefault();
    if (!active) return;
    const dx = e.touches[0].clientX - startX;
    const dy = e.touches[0].clientY - startY;
    if (!pulling) {
      if (dy > START && dy > Math.abs(dx) * 1.5) {
        pulling = true;
        moved = targets();
      } else if (Math.abs(dx) > START || dy < -START) {
        active = false; // sidledes svep (byt kamera) eller uppåt – inte vår sak
        return;
      } else {
        return;
      }
    }
    dist = Math.min(MAX, Math.max(0, dy - START) * RESIST);
    render(false);
  }, { passive: false });

  document.addEventListener('touchend', () => {
    if (!active) return;
    if (pulling) lastPull = Date.now();
    if (pulling && dist >= THRESHOLD) {
      reloading = true;
      active = false;
      ind.classList.add('loading');
      dist = THRESHOLD;
      render(true);
      setTimeout(() => location.reload(), 250);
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
