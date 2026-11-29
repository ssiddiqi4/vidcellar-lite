/**
 * VidCellar Player — boot: facades, lazy activation and public API.
 *
 * Before interaction a player costs one poster image: no <video> and no
 * media request. hls.js is warmed only once a player is nearby (see
 * docs/ARCHITECTURE.md, Part 2).
 *
 *   1. IntersectionObserver ~300px ahead: load the poster and warm hls.js
 *      where it will be needed; a default-open transcript fetches only VTT.
 *   2. Hover / focus / touch = intent: ensure the warm-up has started.
 *   3. Click: build the Player, attach the best source, play.
 *
 * Public API:
 *   VidCellarPlayer.init(root?)              bind new players (AJAX / page builders)
 *   VidCellarPlayer.activate(shell, {startAt}) → Promise<Player>
 *   VidCellarPlayer.get(elementInsideShell)  → Player | null
 *   events on the shell: vidcellar:ready, vidcellar:theater, vidcellar:dock
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;

  function readConfig(shell, facadeRoot) {
    let conf = {};
    try { conf = JSON.parse(shell.getAttribute('data-vcp-config') || '{}') || {}; } catch (e) { conf = {}; }
    // Markup from VidCellar Lite 1.2 (cached pages) carries only data-*.
    if (!conf.mp4 && facadeRoot) conf.mp4 = facadeRoot.getAttribute('data-mp4') || '';
    if (!conf.hls && facadeRoot) conf.hls = facadeRoot.getAttribute('data-hls') || '';
    if (!conf.poster && facadeRoot) {
      const img = facadeRoot.querySelector('.vc-facade-poster');
      if (img && img.getAttribute('src') && img.getAttribute('src').indexOf('data:') !== 0) conf.poster = img.currentSrc || img.src;
    }
    conf.tracks = conf.tracks || {};
    return conf;
  }

  function loadPoster(root) {
    const img = root.querySelector('img[data-src]');
    if (!img) return;
    img.src = img.getAttribute('data-src');
    img.removeAttribute('data-src');
  }

  function warm(shell) {
    if (shell._vcpWarm) return;
    shell._vcpWarm = true;
    const root = shell._vcpRoot;
    loadPoster(root);
    if (VCP.source.needsHlsJs(shell._vcpConf)) {
      // Execute hls.js while a nearby player is idle, rather than merely
      // prefetching it at the browser's discretion. This keeps the click
      // gesture for playback itself; it never creates a media element or
      // requests a playlist/segment until the viewer presses Play.
      VCP.source.loadHlsJs().catch(() => {});
    }
    const tr = shell._vcpTranscript;
    if (tr && shell._vcpConf.transcriptOpen) tr.open();
  }

  function activate(shell, opts) {
    opts = opts || {};
    if (shell._vcpActivation) {
      return shell._vcpActivation.then((p) => {
        if (opts.startAt !== undefined) { p.seek(opts.startAt); if (p.video.paused) p.play(); }
        return p;
      });
    }
    const root = shell._vcpRoot;
    const conf = shell._vcpConf;
    const facade = root.querySelector('.vc-facade');
    const facadeImg = facade && facade.querySelector('img');
    if (facade) facade.classList.add('vc-facade--loading');
    if (!conf.poster && facadeImg && facadeImg.currentSrc && !facadeImg.hasAttribute('data-src')) conf.poster = facadeImg.currentSrc;
    const hadFocus = facade && d.activeElement === facade;

    // Drop the 1.2 template (if any): the 2.0 UI is built in JS.
    const tpl = root.querySelector('template.vc-player-template');
    if (tpl) tpl.remove();

    const p = new VCP.Player(shell, root, conf);
    root.setAttribute('data-vcp-active', '1');

    const removeFacade = () => {
      if (!facade || !facade.parentNode) return;
      facade.remove();
      root.classList.remove('vc-player--facade');
    };
    // The click should immediately reveal the real player. Source selection
    // and buffering continue behind its poster instead of trapping the viewer
    // on the facade's loading spinner.
    root.classList.add('vcp-starting');
    removeFacade();
    ['playing', 'error'].forEach((type) => p.video.addEventListener(type, () => root.classList.remove('vcp-starting'), { once: true }));

    // Source first: its error listener must run before the UI's.
    const ready = VCP.source.attach(p);
    VCP.modules.forEach((m) => {
      try { m.setup(p); } catch (e) { if (w.console) w.console.error('[VidCellar] module ' + m.name, e); }
    });

    if (opts.startAt) {
      p.video.addEventListener('loadedmetadata', () => p.seek(opts.startAt), { once: true });
    }

    shell._vcpActivation = ready
      .then(() => p.play())
      .catch(() => {})
      .then(() => {
        if (p.video.paused && !(p.ads && p.ads.isPlaying())) {
          // Autoplay was refused (or no source): show the real controls.
          removeFacade();
          p.showControls();
        }
        if (p.ads && p.ads.isPlaying()) removeFacade();
        return p;
      });

    if (hadFocus || d.activeElement === d.body) {
      const target = p.playBtn || p.root;
      target.focus({ preventScroll: true });
    }

    try { shell.dispatchEvent(new CustomEvent('vidcellar:ready', { bubbles: true, detail: { player: p } })); } catch (e) {}
    return shell._vcpActivation;
  }

  function bind(shell, root) {
    shell._vcpBound = true;
    shell._vcpRoot = root;
    shell._vcpConf = readConfig(shell, root);

    if (shell.querySelector('.vcp-transcript') && (shell._vcpConf.tracks.subtitles || []).length) {
      new VCP.Transcript(shell, shell._vcpConf);
    }

    const intent = () => {
      warm(shell);
    };
    ['pointerenter', 'focusin', 'touchstart'].forEach((type) => root.addEventListener(type, intent, { once: true, passive: true }));

    const facade = root.querySelector('.vc-facade');
    if (facade) facade.addEventListener('click', () => activate(shell));
    else activate(shell); // no facade (unusual): build immediately
  }

  let observer = null;
  function init(scope) {
    const base = scope || d;
    if (!observer && 'IntersectionObserver' in w) {
      observer = new IntersectionObserver((entries, obs) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) return;
          obs.unobserve(entry.target);
          warm(entry.target);
        });
      }, { rootMargin: '300px 0px' });
    }

    // 2.0 markup: <div data-vcp-shell> … <div class="vc-player" data-vc-facade> …
    base.querySelectorAll('[data-vcp-shell]').forEach((shell) => {
      if (shell._vcpBound) return;
      const root = shell.querySelector('[data-vc-facade]');
      if (!root) return;
      bind(shell, root);
      if (observer) observer.observe(shell); else warm(shell);
    });

    // 1.2 facade markup without a shell (e.g. a page cached before 2.0).
    base.querySelectorAll('.vc-player[data-vc-facade]:not([data-vc-native])').forEach((root) => {
      if (root.closest('[data-vcp-shell]') || root._vcpLegacyBound) return;
      root._vcpLegacyBound = true;
      const shell = d.createElement('div');
      shell.className = 'vcp-shell';
      shell.setAttribute('data-vcp-shell', '');
      const stage = d.createElement('div');
      stage.className = 'vcp-stage';
      root.parentNode.insertBefore(shell, root);
      stage.appendChild(root);
      shell.appendChild(stage);
      bind(shell, root);
      if (observer) observer.observe(shell); else warm(shell);
    });
  }

  VCP.init = init;
  VCP.activate = activate;
  VCP.get = (node) => {
    const shell = node && node.closest ? node.closest('[data-vcp-shell]') : null;
    return shell && shell._vcp ? shell._vcp : null;
  };

  // Older integrations call window.vidCellarInit(root) after AJAX loads.
  const previous = w.vidCellarInit;
  w.vidCellarInit = function (root) {
    init(root);
    if (typeof previous === 'function' && previous !== w.vidCellarInit) {
      try { previous(root); } catch (e) {}
    }
  };

  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', () => init());
  else init();
})(window, document);
