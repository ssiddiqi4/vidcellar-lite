/**
 * VidCellar Player — sticky mini-player.
 *
 * An IntersectionObserver watches the player's place in the page (.vcp-stage).
 * When it scrolls out of view while the video plays, the player itself (not
 * a copy: same <video>, same buffer, no re-request) is switched to
 * position:fixed in the configured corner. The stage keeps its height, so the
 * page never jumps. Close pauses and undocks; Restore scrolls back.
 *
 * Small screens (below the breakpoint): full-width bar at the bottom or
 * top, the desktop corner, or no docking at all (VidCellar → Player).
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el } = VCP.util;
  const t = VCP.t;

  VCP.use('sticky', (p) => {
    const cfg = p.S.sticky;
    const override = p.conf.sticky; // per-player shortcode/block override: true | false | null
    if (override === false || (!cfg.enabled && override !== true)) return;
    if (!p.shell || !('IntersectionObserver' in w)) return;
    const stage = p.shell.querySelector('.vcp-stage');
    if (!stage) return;

    const mq = w.matchMedia ? w.matchMedia('(max-width: ' + (Number(cfg.breakpoint) || 600) + 'px)') : null;
    let docked = false;
    let dismissed = false;
    let outOfView = false;
    let restoring = false;

    // Mini-player controls (visible only while docked).
    const playBtn = el('button', { type: 'button', class: 'vcp-mini-btn vcp-mini-play', 'aria-label': t('Pause'), html: VCP.icon('pause') });
    const restoreBtn = el('button', { type: 'button', class: 'vcp-mini-btn vcp-mini-restore', 'aria-label': t('Back to video'), html: VCP.icon('restore') });
    const closeBtn = el('button', { type: 'button', class: 'vcp-mini-btn vcp-mini-close', 'aria-label': t('Close mini player'), html: VCP.icon('close') });
    const mini = el('div', { class: 'vcp-mini', role: 'group', 'aria-label': t('Mini player') }, [restoreBtn, playBtn, closeBtn]);
    p.root.appendChild(mini);

    const syncPlayIcon = () => {
      const playing = !p.video.paused && !p.video.ended;
      p.setIcon(playBtn, playing ? 'pause' : 'play', playing ? t('Pause') : t('Play'));
    };
    p.on('play', syncPlayIcon);
    p.on('pause', syncPlayIcon);

    function mode() {
      if (mq && mq.matches) {
        if (cfg.mobile === 'off') return '';
        if (cfg.mobile === 'bottom' || cfg.mobile === 'top') return 'bar-' + cfg.mobile;
      }
      return cfg.position || 'bottom-right';
    }

    function blocked() {
      return p.root.classList.contains('vcp-fullscreen') || p.root.classList.contains('vcp-pip') || p.disabled;
    }

    function dock() {
      const m = mode();
      if (docked || !m || blocked()) return;
      docked = true;
      stage.style.height = stage.offsetHeight + 'px';
      stage.classList.add('vcp-stage--placeholder');
      p.root.classList.add('vcp-docked', 'vcp-docked--' + m);
      p.root.setAttribute('data-vcp-dock', m);
      syncPlayIcon();
      p.emit('dock', m);
      dispatch(true);
    }

    function undock() {
      if (!docked) return;
      docked = false;
      const m = p.root.getAttribute('data-vcp-dock');
      p.root.classList.remove('vcp-docked', 'vcp-docked--' + m);
      p.root.removeAttribute('data-vcp-dock');
      stage.style.height = '';
      stage.classList.remove('vcp-stage--placeholder');
      p.emit('undock');
      dispatch(false);
    }

    function dispatch(on) {
      try { p.shell.dispatchEvent(new CustomEvent('vidcellar:dock', { bubbles: true, detail: { docked: on, player: p } })); } catch (e) {}
    }

    function evaluate() {
      const playing = !p.video.paused && !p.video.ended;
      const want = outOfView && !dismissed && !restoring && (playing || (!cfg.onlyPlaying && p.video.currentTime > 0)) && !!mode();
      if (want) dock(); else if (docked && (!outOfView || dismissed || !mode())) undock();
    }

    const io = new IntersectionObserver((entries) => {
      const entry = entries[entries.length - 1];
      // Dock when less than ~35% of the player is visible.
      outOfView = !entry.isIntersecting || entry.intersectionRatio < 0.35;
      if (!outOfView) { dismissed = false; restoring = false; }
      evaluate();
    }, { threshold: [0, 0.35, 0.6] });
    io.observe(stage);

    p.on('play', () => { if (!outOfView) dismissed = false; evaluate(); });
    p.on('pause', () => { if (cfg.onlyPlaying && !docked) evaluate(); });
    p.on('ended', () => { undock(); });
    p.on('beforefullscreen', undock);
    p.on('pip', (on) => { if (on) undock(); else evaluate(); });
    if (mq && mq.addEventListener) mq.addEventListener('change', () => { if (docked) { undock(); evaluate(); } });

    playBtn.addEventListener('click', (e) => { e.stopPropagation(); p.toggle(); });
    closeBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      dismissed = true;
      p.pause();
      undock();
    });
    restoreBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      restoring = true;
      undock();
      const reduce = w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches;
      stage.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
      p.root.focus({ preventScroll: true });
      // If the scroll is cancelled, allow docking again later.
      setTimeout(() => { restoring = false; }, 1500);
    });
    p.root.addEventListener('keydown', (e) => {
      if (docked && e.key === 'Escape') { e.preventDefault(); closeBtn.click(); }
    });

    p.sticky = { dock, undock, isDocked: () => docked };
  });
})(window, document);
