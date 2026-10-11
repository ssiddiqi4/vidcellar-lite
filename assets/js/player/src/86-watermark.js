/**
 * VidCellar Player — dynamic forensic watermark (2.2).
 *
 * Draws the viewer's identity (email, username, IP, session ID — whatever
 * the site owner enabled) and a live timestamp on a <canvas> laid over the
 * video. The block jumps to a random position, with a random opacity, every
 * N seconds (N itself random between the configured min and max), and a
 * second, fainter "ghost" line moves independently so the mark cannot be
 * cropped out of a recording.
 *
 * - Identity comes from the playback session (/stream/session), never from
 *   the cacheable page HTML, so every viewer sees their own.
 * - The canvas lives inside the player root, so it stays visible in
 *   fullscreen and theater mode. It ignores the pointer.
 * - Tamper resistance: removing, hiding, shrinking or restyling the canvas
 *   in developer tools is detected (MutationObserver + periodic check). The
 *   canvas is restored, and after repeated tampering playback pauses.
 * - Picture-in-Picture (the PiP window cannot show overlays) is disabled,
 *   and iPhone's system fullscreen is replaced by a full-window player.
 * - prefers-reduced-motion: positions change with no fade animation.
 *
 * This deters and traces screen recording; no web page can prevent it.
 *
 * Standalone use (any container that holds a <video>):
 *   const wm = VidCellarPlayer.Watermark.mount(container, {lines: ['a@b.c'], time: true}, videoEl);
 *   wm.destroy();
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const t = VCP.t;

  const SIZE = { small: 0.026, medium: 0.034, large: 0.045 };
  const reduceMotion = () => w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const rand = (min, max) => min + Math.random() * (max - min);
  const pad = (n) => String(n).padStart(2, '0');

  function hexToRgb(hex) {
    const m = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(String(hex || ''));
    return m ? [parseInt(m[1], 16), parseInt(m[2], 16), parseInt(m[3], 16)] : [255, 255, 255];
  }

  class Watermark {
    /**
     * @param {HTMLElement} container  Positioned element covering the video.
     * @param {object}      opts       {lines[], time, serverTime, intervalMin, intervalMax,
     *                                  opacityMin, opacityMax, size, color, tamperPause}
     * @param {HTMLVideoElement} [video]  Paused on repeated tampering.
     */
    constructor(container, opts, video) {
      this.container = container;
      this.video = video || null;
      this.o = Object.assign({
        lines: [], time: true, serverTime: 0, intervalMin: 5, intervalMax: 10,
        opacityMin: 0.25, opacityMax: 0.5, size: 'medium', color: '#ffffff', tamperPause: true,
      }, opts || {});
      if (this.o.intervalMax < this.o.intervalMin) this.o.intervalMax = this.o.intervalMin;
      this.clockOffset = this.o.serverTime ? this.o.serverTime * 1000 - Date.now() : 0;
      this.rgb = hexToRgb(this.o.color);
      this.tampered = 0;
      this.alive = true;
      // Main block and ghost line: position (0–1 of free space) and opacity.
      this.main = { fx: Math.random(), fy: Math.random(), alpha: rand(this.o.opacityMin, this.o.opacityMax), fade: 1 };
      this.ghost = { fx: Math.random(), fy: Math.random(), alpha: Math.max(0.06, this.o.opacityMin * 0.45), fade: 1 };
      this.build();
      this.resize();
      this.draw();
      this.scheduleMove(this.main, true);
      this.scheduleMove(this.ghost, false);
      this.clock = this.o.time ? setInterval(() => this.draw(), 1000) : null;
      this.guard = setInterval(() => this.check(), 1500);
    }

    build() {
      const c = d.createElement('canvas');
      // Random class + inline styles: no stable selector to hide it with.
      this.cls = 'vcp-wm-' + Math.random().toString(36).slice(2, 9);
      c.className = 'vcp-watermark ' + this.cls;
      c.setAttribute('aria-hidden', 'true');
      this.applyStyle(c);
      this.canvas = c;
      this.ctx = c.getContext('2d');
      this.container.appendChild(c);

      if ('ResizeObserver' in w) {
        this.ro = new ResizeObserver(() => { this.resize(); this.draw(); });
        this.ro.observe(this.container);
      } else {
        this.onResize = () => { this.resize(); this.draw(); };
        w.addEventListener('resize', this.onResize);
      }
      this.mo = new MutationObserver((records) => {
        for (const r of records) {
          if (r.type === 'childList' && !this.canvas.isConnected) { this.restore('removed'); return; }
          if (r.type === 'attributes' && r.target === this.canvas) { this.restore('restyled'); return; }
        }
      });
      this.mo.observe(this.container, { childList: true });
      this.mo.observe(c, { attributes: true, attributeFilter: ['style', 'class', 'hidden', 'width', 'height'] });
    }

    applyStyle(c) {
      const s = 'position:absolute!important;inset:0!important;width:100%!important;height:100%!important;'
        + 'display:block!important;visibility:visible!important;opacity:1!important;pointer-events:none!important;'
        + 'z-index:2147483000!important;transform:none!important;filter:none!important;clip-path:none!important;mix-blend-mode:normal!important;';
      c.setAttribute('style', s);
      c.removeAttribute('hidden');
    }

    resize() {
      const rect = this.container.getBoundingClientRect();
      const dpr = Math.min(3, w.devicePixelRatio || 1);
      this.cssW = Math.max(1, rect.width);
      this.cssH = Math.max(1, rect.height);
      this.mo && this.mo.disconnect();
      this.canvas.width = Math.round(this.cssW * dpr);
      this.canvas.height = Math.round(this.cssH * dpr);
      if (this.mo) {
        this.mo.observe(this.container, { childList: true });
        this.mo.observe(this.canvas, { attributes: true, attributeFilter: ['style', 'class', 'hidden', 'width', 'height'] });
      }
      this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    }

    now() {
      const n = new Date(Date.now() + this.clockOffset);
      return n.getFullYear() + '-' + pad(n.getMonth() + 1) + '-' + pad(n.getDate()) + ' ' + pad(n.getHours()) + ':' + pad(n.getMinutes()) + ':' + pad(n.getSeconds());
    }

    text() {
      const lines = (this.o.lines || []).slice(0, 5);
      if (this.o.time) lines.push(this.now());
      return lines;
    }

    draw() {
      if (!this.alive) return;
      const ctx = this.ctx;
      const W = this.cssW;
      const H = this.cssH;
      ctx.clearRect(0, 0, W, H);
      const base = Math.min(H, W * 0.5625);
      const fs = Math.max(11, Math.round(base * (SIZE[this.o.size] || SIZE.medium)));
      const lh = Math.round(fs * 1.28);
      const lines = this.text();
      if (!lines.length) return;
      ctx.textBaseline = 'top';
      ctx.font = '600 ' + fs + 'px system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif';
      const bw = Math.max.apply(null, lines.map((l) => ctx.measureText(l).width));
      const bh = lines.length * lh;
      const pad = Math.round(fs * 0.8);
      const [r, g, b] = this.rgb;

      // Main block.
      const x = pad + this.main.fx * Math.max(0, W - bw - pad * 2);
      const y = pad + this.main.fy * Math.max(0, H - bh - pad * 2);
      ctx.save();
      ctx.globalAlpha = this.main.alpha * this.main.fade;
      ctx.shadowColor = 'rgba(0,0,0,0.65)';
      ctx.shadowBlur = Math.max(2, fs * 0.18);
      ctx.shadowOffsetX = 1;
      ctx.shadowOffsetY = 1;
      ctx.fillStyle = 'rgb(' + r + ',' + g + ',' + b + ')';
      lines.forEach((line, i) => ctx.fillText(line, x, y + i * lh));
      ctx.restore();

      // Ghost: one smaller line (identity or time), elsewhere, very faint.
      const ghostText = (this.o.lines && this.o.lines[0]) || this.now();
      const gfs = Math.max(10, Math.round(fs * 0.75));
      ctx.save();
      ctx.font = '500 ' + gfs + 'px system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif';
      const gw = ctx.measureText(ghostText).width;
      const gx = pad + this.ghost.fx * Math.max(0, W - gw - pad * 2);
      const gy = pad + this.ghost.fy * Math.max(0, H - gfs - pad * 2);
      ctx.globalAlpha = this.ghost.alpha * this.ghost.fade;
      ctx.fillStyle = 'rgb(' + r + ',' + g + ',' + b + ')';
      ctx.fillText(ghostText, gx, gy);
      ctx.restore();
    }

    /** Fade out → jump → fade in, then schedule the next jump. */
    scheduleMove(spot, isMain) {
      const delay = rand(this.o.intervalMin, this.o.intervalMax) * (isMain ? 1000 : 1370);
      spot.timer = setTimeout(() => {
        if (!this.alive) return;
        const jump = () => {
          spot.fx = Math.random();
          spot.fy = Math.random();
          if (isMain) spot.alpha = rand(this.o.opacityMin, this.o.opacityMax);
        };
        if (reduceMotion()) {
          jump();
          this.draw();
          this.scheduleMove(spot, isMain);
          return;
        }
        this.animate(spot, 1, 0, 280, () => {
          jump();
          this.animate(spot, 0, 1, 380, () => this.scheduleMove(spot, isMain));
        });
      }, delay);
    }

    animate(spot, from, to, ms, done) {
      const start = performance.now();
      const step = (now) => {
        if (!this.alive) return;
        const k = Math.min(1, (now - start) / ms);
        spot.fade = from + (to - from) * k;
        this.draw();
        if (k < 1) w.requestAnimationFrame(step);
        else done();
      };
      w.requestAnimationFrame(step);
    }

    /** Periodic integrity check (catches CSS rules injected elsewhere). */
    check() {
      if (!this.alive) return;
      const c = this.canvas;
      if (!c.isConnected || c.parentNode !== this.container) { this.restore('removed'); return; }
      const cs = w.getComputedStyle(c);
      const rect = c.getBoundingClientRect();
      const cont = this.container.getBoundingClientRect();
      const hidden = cs.display === 'none' || cs.visibility !== 'visible' || Number(cs.opacity) < 0.9
        || (cont.width > 40 && rect.width < cont.width * 0.9) || (cont.height > 40 && rect.height < cont.height * 0.9)
        || (cs.transform && cs.transform !== 'none') || (cs.filter && cs.filter !== 'none') || (cs.clipPath && cs.clipPath !== 'none');
      if (hidden) this.restore('hidden');
    }

    restore(why) {
      if (!this.alive) return;
      this.tampered++;
      if (!this.canvas.isConnected || this.canvas.parentNode !== this.container) this.container.appendChild(this.canvas);
      this.mo.disconnect();
      this.applyStyle(this.canvas);
      this.canvas.className = 'vcp-watermark ' + this.cls;
      this.resize();
      this.draw();
      if (this.o.tamperPause && this.tampered >= 2 && this.video && !this.video.paused) {
        try { this.video.pause(); } catch (e) {}
        if (typeof this.onTamper === 'function') this.onTamper(why, this.tampered);
      }
    }

    update(opts) {
      Object.assign(this.o, opts || {});
      if (opts && opts.serverTime) this.clockOffset = opts.serverTime * 1000 - Date.now();
      this.draw();
    }

    destroy() {
      this.alive = false;
      clearTimeout(this.main.timer);
      clearTimeout(this.ghost.timer);
      clearInterval(this.clock);
      clearInterval(this.guard);
      if (this.mo) this.mo.disconnect();
      if (this.ro) this.ro.disconnect();
      if (this.onResize) w.removeEventListener('resize', this.onResize);
      if (this.canvas && this.canvas.parentNode) this.canvas.parentNode.removeChild(this.canvas);
    }
  }

  VCP.Watermark = {
    mount: (container, opts, video) => new Watermark(container, opts, video),
    Class: Watermark,
  };

  // ------------------------------------------------------------------
  // Player integration
  // ------------------------------------------------------------------

  /** Full-window "fullscreen" for iPhone, whose system player hides overlays. */
  function usePseudoFullscreen(p) {
    const root = p.root;
    const native = !!(root.requestFullscreen || root.webkitRequestFullscreen);
    const toggle = (force) => {
      const on = typeof force === 'boolean' ? force : !root.classList.contains('vcp-pseudo-fs');
      root.classList.toggle('vcp-pseudo-fs', on);
      root.classList.toggle('vcp-fullscreen', on);
      d.documentElement.classList.toggle('vcp-pseudo-fs-open', on);
      if (p.fsBtn) p.setIcon(p.fsBtn, on ? 'fullscreenExit' : 'fullscreen', on ? t('Exit fullscreen') : t('Fullscreen'));
      p.emit('fullscreen', on);
    };
    if (!native) {
      p.toggleFullscreen = () => toggle();
      root.addEventListener('keydown', (e) => { if (e.key === 'Escape' && root.classList.contains('vcp-pseudo-fs')) toggle(false); });
    }
    // If iOS still enters its own fullscreen (double-tap, rotation), leave it.
    p.video.addEventListener('webkitbeginfullscreen', () => {
      try { p.video.webkitExitFullscreen(); } catch (e) {}
      setTimeout(() => toggle(true), 50);
    });
  }

  function disablePip(p) {
    const v = p.video;
    try { v.disablePictureInPicture = true; } catch (e) {}
    v.setAttribute('disablepictureinpicture', '');
    v.setAttribute('x-webkit-airplay', 'deny');
    if (p.pipBtn) { p.pipBtn.hidden = true; p.pipBtn.setAttribute('aria-hidden', 'true'); }
    p.togglePip = () => p.announce(t('Picture-in-picture is not available.'));
    v.addEventListener('enterpictureinpicture', () => { try { d.exitPictureInPicture(); } catch (e) {} });
    v.addEventListener('webkitpresentationmodechanged', () => {
      if (v.webkitPresentationMode === 'picture-in-picture' && typeof v.webkitSetPresentationMode === 'function') {
        v.webkitSetPresentationMode('inline');
      }
    });
  }

  VCP.use('watermark', (p) => {
    let wm = null;
    p.on('secure', (session) => {
      if (!session || !session.watermark) {
        if (session && session.pip === false) disablePip(p);
        return;
      }
      const opts = session.watermark;
      p.root.classList.add('vcp-watermarked');
      wm = new Watermark(p.root, opts, p.video);
      wm.onTamper = () => {
        p.errorBox.textContent = t('Playback paused: the video watermark was modified.');
        p.errorBox.hidden = false;
      };
      if (session.pip === false) disablePip(p);
      usePseudoFullscreen(p);
      p.watermark = wm;
    });
    p.on('securerefresh', (session) => {
      if (wm && session && session.watermark) wm.update({ serverTime: session.watermark.serverTime });
    });
    p.on('locked', () => { if (wm) { wm.destroy(); wm = null; } });
    p.on('destroy', () => { if (wm) { wm.destroy(); wm = null; } });
  });
})(window, document);
