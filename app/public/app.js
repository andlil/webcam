(() => {
  'use strict';

  const cfg = JSON.parse(document.getElementById('cfg').textContent);
  const grid = document.getElementById('grid');

  // Unik id för den här sidvisningen – används för hjärtslag från MJPEG-proxyn
  const SID = Array.from(crypto.getRandomValues(new Uint8Array(12)), b => (b % 36).toString(36)).join('');
  // 1x1 transparent GIF – att sätta src till denna stänger en pågående ström
  const BLANK = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';

  const STALL_WARN_S = 5;    // ingen bildruta på 5 s  -> gul
  const STALL_RESET_S = 12;  // ingen bildruta på 12 s -> koppla upp igen
  const FIRST_FRAME_S = 15;  // ingen första bildruta på 15 s -> fel
  const FIRST_VIDEO_S = 20;  // ingen video på 20 s -> fel (HLS behöver några sekunder att starta)
  const POLL_TIMEOUT_MS = 15000;
  const MAX_BACKOFF_MS = 15000;

  const fmtTime = ts => new Date(ts).toLocaleTimeString('sv-SE');
  const el = (tag, cls, text) => {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text) e.textContent = text;
    return e;
  };

  let fullTile = null;

  class Tile {
    constructor(cam) {
      this.cam = cam;
      this.running = false;
      this.mode = null;       // 'poll' | 'stream' (MJPEG) | 'video' (H.264 via HLS)
      this.timer = null;
      this.pending = null;    // bild som håller på att laddas (poll)
      this.streamImg = null;  // aktuell MJPEG-<img>
      this.streamStarted = 0;
      this.videoEl = null;    // aktuell <video> (H.264)
      this.hls = null;        // hls.js-instans när webbläsaren saknar inbyggd HLS
      this.videoStarted = 0;
      this.lastProgress = 0;
      this.lastTime = -1;
      this.needsTap = false;  // iOS i strömsparläge spelar inte upp automatiskt
      this.failures = 0;
      this.lastOk = 0;
      this.state = null;

      this.el = el('div', 'tile' + (cam.fit === 'cover' ? ' fit-cover' : ''));
      this.media = el('div', 'media');
      const label = el('div', 'label');
      label.append(el('span', 'dot'), el('span', 'name', cam.name));
      this.info = el('span', 'info');
      label.append(this.info);
      this.offlineMsg = el('div', 'offline-msg');
      this.el.append(this.media, this.offlineMsg, label);
      this.el.addEventListener('click', () => {
        if (Date.now() - lastSwipe < 400) return;
        if (this.needsTap && this.videoEl) {
          // Uppspelningen stoppades av iOS – ett tryck räknas som tillåtelse
          this.setNeedsTap(false);
          this.videoEl.play().catch(() => {});
          return;
        }
        fullTile === this ? exitFull() : enterFull(this);
      });
      this.setState('loading');
    }

    get isFull() { return fullTile === this; }

    desiredMode() {
      if (this.cam.type === 'snapshot') return 'poll';
      if (this.cam.grid === 'snapshot' && !this.isFull) return 'poll';
      return this.cam.type === 'h264' ? 'video' : 'stream';
    }

    setState(state) {
      if (state !== this.state) {
        this.el.classList.remove('ok', 'loading', 'stale', 'offline');
        this.el.classList.add(state);
        this.state = state;
      }
      this.info.textContent = (state === 'stale' || state === 'offline') && this.lastOk
        ? fmtTime(this.lastOk) : '';
      if (state === 'offline') {
        this.offlineMsg.replaceChildren(
          el('strong', '', 'Ingen kontakt'),
          el('small', '', this.lastOk
            ? `Senaste bild ${fmtTime(this.lastOk)}`
            : 'Kameran har inte svarat'),
          el('small', '', 'Försöker igen…'),
        );
      }
    }

    backoff() {
      const base = Math.max(2000, this.cam.interval * 1000);
      return Math.min(MAX_BACKOFF_MS, base * 2 ** Math.min(this.failures - 1, 4));
    }

    start() {
      this.stop();
      this.running = true;
      this.mode = this.desiredMode();
      this.failures = 0;
      if (!this.lastOk && this.state !== 'offline') this.setState('loading');
      if (this.mode === 'poll') this.poll();
      else if (this.mode === 'video') this.openVideo();
      else this.openStream();
    }

    stop() {
      this.running = false;
      clearTimeout(this.timer);
      if (this.pending) {
        this.pending.onload = this.pending.onerror = null;
        this.pending.src = BLANK;
        this.pending = null;
      }
      this.closeStream(true);
      this.closeVideo(true);
    }

    /* ---------- Stillbilder (snapshot, eller MJPEG i "grid = snapshot") ---------- */

    poll() {
      if (!this.running) return;
      const frame = this.cam.type === 'snapshot' ? '' : '&mode=frame';
      const img = new Image();
      img.decoding = 'async';
      img.alt = '';
      this.pending = img;

      const finish = ok => {
        if (this.pending !== img) return;
        this.pending = null;
        clearTimeout(timeout);
        if (!this.running) return;
        if (ok) {
          this.media.replaceChildren(img); // byt bild utan flimmer
          this.failures = 0;
          this.lastOk = Date.now();
          this.setState('ok');
        } else {
          img.onload = img.onerror = null;
          img.src = BLANK;
          this.failures++;
          this.setState(this.failures >= 2 || !this.lastOk ? 'offline' : 'stale');
        }
        this.timer = setTimeout(() => this.poll(), ok ? this.cam.interval * 1000 : this.backoff());
      };
      const timeout = setTimeout(() => finish(false), POLL_TIMEOUT_MS);
      img.onload = () => finish(true);
      img.onerror = () => finish(false);
      img.src = `cam.php?id=${encodeURIComponent(this.cam.id)}${frame}&t=${Date.now()}`;
    }

    /* ---------- MJPEG live ---------- */

    openStream() {
      if (!this.running) return;
      this.closeStream(true);
      const img = new Image();
      img.alt = '';
      this.streamImg = img;
      this.streamStarted = Date.now();
      img.onload = () => { if (this.streamImg === img) this.streamOk(); };
      img.onerror = () => { if (this.streamImg === img) this.streamFailed(); };
      img.src = `cam.php?id=${encodeURIComponent(this.cam.id)}&mode=stream&sid=${SID}&t=${Date.now()}`;
      // Lägg den nya strömmen ovanpå senaste bilden tills den levererar
      this.media.append(img);
    }

    closeStream(keepImage = false) {
      const img = this.streamImg;
      if (!img) return;
      this.streamImg = null;
      img.onload = img.onerror = null;
      if (!keepImage) {
        img.src = BLANK; // stänger anslutningen
        img.remove();
        return;
      }
      // Behåll senaste bildrutan som "frusen" bakgrund: kopiera till canvas
      // innan anslutningen stängs (gäller bara om bilden har innehåll)
      try {
        this.freeze(img, img.naturalWidth, img.naturalHeight);
      } catch {
        img.remove();
      }
      img.src = BLANK;
    }

    /** Ersätter en ström/video med en stillbild av senaste bildrutan. */
    freeze(source, w, h) {
      if (w > 1) {
        const c = document.createElement('canvas');
        c.width = w;
        c.height = h;
        c.getContext('2d').drawImage(source, 0, 0, w, h);
        const still = new Image();
        still.alt = '';
        still.src = c.toDataURL('image/jpeg', 0.8);
        source.replaceWith(still);
        // städa äldre stillbilder
        [...this.media.children].forEach(ch => { if (ch !== still) ch.remove(); });
      } else {
        source.remove();
      }
    }

    streamOk(lastFrameAt = Date.now()) {
      this.failures = 0;
      this.lastOk = Math.max(this.lastOk, lastFrameAt);
      this.setState('ok');
      // ta bort gamla bilder under den levande strömmen
      [...this.media.children].forEach(ch => { if (ch !== this.streamImg) ch.remove(); });
    }

    streamFailed() {
      this.closeStream(true);
      this.failures++;
      const recent = this.lastOk && Date.now() - this.lastOk < STALL_RESET_S * 1000;
      this.setState(recent && this.failures < 2 ? 'stale' : 'offline');
      clearTimeout(this.timer);
      this.timer = setTimeout(() => this.openStream(), this.failures === 1 ? 1000 : this.backoff());
    }

    /** Anropas med svaret från status.php (sekunder sedan senaste bildruta). */
    health(age, now) {
      if (!this.running || this.mode !== 'stream' || !this.streamImg) return;
      const sinceStart = (now - this.streamStarted) / 1000;
      // Gäller hjärtslaget den här anslutningen (inte en tidigare)?
      const lastFrameAt = age === null ? 0 : now - age * 1000;
      if (lastFrameAt && lastFrameAt >= this.streamStarted - 1500) {
        if (age <= STALL_WARN_S) this.streamOk(lastFrameAt);
        else if (age <= STALL_RESET_S) this.setState('stale');
        else this.streamFailed();
      } else if (sinceStart > FIRST_FRAME_S) {
        this.streamFailed();
      }
    }

    /* ---------- H.264 via HLS (go2rtc) ---------- */

    openVideo() {
      if (!this.running) return;
      this.closeVideo(true);
      const v = document.createElement('video');
      // Ljudlös + playsinline krävs för automatisk uppspelning på iOS
      v.muted = true;
      v.defaultMuted = true;
      v.playsInline = true;
      v.autoplay = true;
      v.setAttribute('muted', '');
      v.setAttribute('playsinline', '');
      v.disablePictureInPicture = true;
      this.videoEl = v;
      this.videoStarted = Date.now();
      this.lastProgress = 0;
      this.lastTime = -1;

      v.addEventListener('timeupdate', () => {
        if (this.videoEl !== v || v.currentTime === this.lastTime) return;
        this.lastTime = v.currentTime;
        this.lastProgress = this.lastOk = Date.now();
        if (this.state !== 'ok' || this.media.children.length > 1) this.videoOk();
      });
      v.addEventListener('error', () => { if (this.videoEl === v) this.videoFailed(); });
      // Den nya videon läggs ovanpå senaste bilden tills den spelar
      this.media.append(v);

      const src = `cam.php?id=${encodeURIComponent(this.cam.id)}&mode=hls&t=${Date.now()}`;
      if (NATIVE_HLS) {
        v.src = src; // Safari (iPhone/iPad/Mac) spelar HLS själv
        this.play(v);
        return;
      }
      loadHls().then(Hls => {
        if (this.videoEl !== v) return;
        if (!Hls || !Hls.isSupported()) {
          this.videoFailed();
          return;
        }
        const hls = new Hls({
          liveSyncDurationCount: 2,
          manifestLoadingMaxRetry: 2,
          levelLoadingMaxRetry: 2,
          fragLoadingMaxRetry: 2,
        });
        this.hls = hls;
        hls.on(Hls.Events.ERROR, (_, data) => {
          if (data.fatal && this.videoEl === v) this.videoFailed();
        });
        hls.loadSource(src);
        hls.attachMedia(v);
        this.play(v);
      });
    }

    play(v) {
      const p = v.play();
      if (p && p.catch) {
        p.catch(err => {
          if (this.videoEl === v && err && err.name === 'NotAllowedError') this.setNeedsTap(true);
        });
      }
    }

    setNeedsTap(on) {
      this.needsTap = on;
      this.el.classList.toggle('needs-tap', on);
      if (on) this.videoStarted = Date.now(); // ge användaren tid att trycka
    }

    closeVideo(keepImage = false) {
      const v = this.videoEl;
      if (!v) return;
      this.videoEl = null;
      this.setNeedsTap(false);
      try {
        if (keepImage) this.freeze(v, v.videoWidth, v.videoHeight);
        else v.remove();
      } catch {
        v.remove();
      }
      if (this.hls) {
        this.hls.destroy();
        this.hls = null;
      }
      v.pause();
      v.removeAttribute('src');
      v.load(); // släpper anslutningen
      v.remove();
    }

    videoOk() {
      this.failures = 0;
      this.setState('ok');
      [...this.media.children].forEach(ch => { if (ch !== this.videoEl) ch.remove(); });
    }

    videoFailed() {
      this.closeVideo(true);
      this.failures++;
      const recent = this.lastOk && Date.now() - this.lastOk < STALL_RESET_S * 1000;
      this.setState(recent && this.failures < 2 ? 'stale' : 'offline');
      clearTimeout(this.timer);
      this.timer = setTimeout(() => this.openVideo(), this.failures === 1 ? 1000 : this.backoff());
    }

    /** Vakthund: videon måste gå framåt, annars kopplar vi upp igen. */
    videoHealth(now) {
      if (!this.running || this.mode !== 'video' || !this.videoEl || this.needsTap) return;
      if (this.lastProgress) {
        const age = (now - this.lastProgress) / 1000;
        if (age > STALL_RESET_S) this.videoFailed();
        else if (age > STALL_WARN_S) this.setState('stale');
      } else if ((now - this.videoStarted) / 1000 > FIRST_VIDEO_S) {
        this.videoFailed();
      }
    }
  }

  // Inbyggd HLS bara i Apples webbläsare (alla webbläsare på iPhone/iPad bygger på den):
  // där är den beprövad och snål med batteriet. Andra webbläsare som säger att de
  // klarar HLS (t.ex. nyare Chromium) kan inte alltid tolka go2rtc:s segment.
  const NATIVE_HLS = /Apple/.test(navigator.vendor || '')
    && !!document.createElement('video').canPlayType('application/vnd.apple.mpegurl');

  // hls.js laddas bara i webbläsare som inte spelar HLS själva (inte Safari)
  let hlsPromise = null;
  function loadHls() {
    if (window.Hls) return Promise.resolve(window.Hls);
    hlsPromise ??= new Promise(resolve => {
      const s = document.createElement('script');
      s.src = 'vendor/hls.light.min.js';
      s.onload = () => resolve(window.Hls);
      s.onerror = () => { hlsPromise = null; resolve(null); };
      document.head.append(s);
    });
    return hlsPromise;
  }

  const tiles = cfg.cameras.map(c => new Tile(c));
  grid.append(...tiles.map(t => t.el));

  /* ---------- Layout ---------- */

  function layout() {
    const n = tiles.length;
    let cols = Math.ceil(Math.sqrt(n));
    if (cfg.layout === 'auto') {
      // Välj det kolumnantal som ger störst synlig bildyta för 16:9-bilder
      const W = grid.clientWidth, H = grid.clientHeight, A = 16 / 9;
      let best = 0;
      for (let c = 1; c <= n; c++) {
        const r = Math.ceil(n / c);
        const h = Math.min(W / c / A, H / r);
        const area = h * h * A;
        if (area > best + 1) { best = area; cols = c; }
      }
    }
    const rows = Math.ceil(n / cols);
    grid.style.gridTemplateColumns = `repeat(${cols}, minmax(0, 1fr))`;
    grid.style.gridTemplateRows = `repeat(${rows}, minmax(0, 1fr))`;
  }
  layout();
  window.addEventListener('resize', layout);

  /* ---------- Helskärm ---------- */

  function enterFull(tile) {
    if (fullTile) fullTile.el.classList.remove('full');
    fullTile = tile;
    tile.el.classList.add('full');
    document.body.classList.add('has-full');
    // Pausa övriga kameror (sparar batteri och anslutningar)
    for (const t of tiles) {
      if (t === tile) {
        if (!t.running || t.mode !== t.desiredMode()) t.start();
      } else {
        t.stop();
      }
    }
  }

  function exitFull() {
    if (!fullTile) return;
    fullTile.el.classList.remove('full');
    fullTile = null;
    document.body.classList.remove('has-full');
    layout();
    startAll();
  }

  function step(dir) {
    if (!fullTile || tiles.length < 2) return;
    const i = tiles.indexOf(fullTile);
    enterFull(tiles[(i + dir + tiles.length) % tiles.length]);
  }

  // Svep vänster/höger i helskärm för att byta kamera
  let touchX = 0, touchY = 0, lastSwipe = 0;
  grid.addEventListener('touchstart', e => {
    touchX = e.changedTouches[0].clientX;
    touchY = e.changedTouches[0].clientY;
  }, { passive: true });
  grid.addEventListener('touchend', e => {
    if (!fullTile) return;
    const dx = e.changedTouches[0].clientX - touchX;
    const dy = e.changedTouches[0].clientY - touchY;
    if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) {
      lastSwipe = Date.now();
      step(dx < 0 ? 1 : -1);
    }
  }, { passive: true });

  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') exitFull();
    else if (e.key === 'ArrowRight') step(1);
    else if (e.key === 'ArrowLeft') step(-1);
  });

  /* ---------- Start/stopp & hälsokontroll ---------- */

  function startAll() {
    for (const t of tiles) {
      if (fullTile && t !== fullTile) continue;
      if (!t.running || t.mode !== t.desiredMode()) t.start();
    }
  }
  function stopAll() { tiles.forEach(t => t.stop()); }

  let healthBusy = false;
  async function checkHealth() {
    if (document.hidden || healthBusy) return;
    if (!tiles.some(t => t.running && t.mode === 'stream')) return;
    healthBusy = true;
    try {
      const res = await fetch(`status.php?sid=${SID}`, { cache: 'no-store' });
      if (!res.ok) return;
      const data = await res.json();
      const now = Date.now();
      for (const t of tiles) {
        if (t.cam.id in data.cams) t.health(data.cams[t.cam.id], now);
      }
    } catch {
      // Servern själv nås inte – visa det på alla strömmar
      tiles.forEach(t => { if (t.running && t.mode === 'stream') t.streamFailed(); });
    } finally {
      healthBusy = false;
    }
  }
  setInterval(checkHealth, 3000);
  setInterval(() => {
    if (document.hidden) return;
    const now = Date.now();
    tiles.forEach(t => t.videoHealth(now));
  }, 2000);

  // Stäng alla anslutningar när appen/fliken inte syns (viktigt på iOS)
  document.addEventListener('visibilitychange', () => {
    document.hidden ? stopAll() : startAll();
  });
  window.addEventListener('pageshow', e => { if (e.persisted) startAll(); });
  window.addEventListener('pagehide', stopAll);
  window.addEventListener('online', () => { stopAll(); startAll(); });

  startAll();
})();
