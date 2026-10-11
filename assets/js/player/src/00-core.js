/**
 * VidCellar Player 2.0 — core: namespace, settings, i18n, icons, helpers.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 *
 * Source layout (concatenated in file-name order by tools/build-player.js
 * into assets/js/vidcellar-player.js; no third-party runtime):
 *
 *   00-core.js        namespace, helpers, icons, preferences
 *   10-vtt.js         WebVTT parser + loader (subtitles, chapters, transcript)
 *   20-source.js      source selection: native HLS → hls.js → MP4, quality levels
 *   30-player.js      Player class: video, control bar, scrubber, keyboard, view modes
 *   40-menu.js        settings menu (speed, quality, subtitles, audio, chapters)
 *   50-chapters.js    chapter markers, hover titles, chapter menu
 *   55-captions.js    multi-language subtitles rendered over the video
 *   60-audio.js       audio language switching (HLS, native, synced external files)
 *   70-transcript.js  searchable, synchronised transcript
 *   80-sticky.js      scroll-docked mini-player
 *   85-branding.js    logo / watermark overlay
 *   88-ads.js         pre-roll / mid-roll breaks (VidCellar Pro)
 *   99-boot.js        facades, lazy activation, public API
 *
 * Each module registers itself with VCP.use(name, setup(player)).
 */
(function (w, d) {
  'use strict';

  const VCP = (w.VidCellarPlayer = w.VidCellarPlayer || {});
  const cfg = w.vidCellarPlayer || {};

  VCP.version = '2.0.0';
  VCP.config = cfg;

  const defaultSettings = {
    controls: {
      play: true, progress: true, time: true, volume: true, chapters: true, speed: true,
      quality: true, captions: true, audio: true, transcript: true, pip: true, theater: true, fullscreen: true,
    },
    bigPlay: true,
    speeds: [0.25, 0.5, 0.75, 1, 1.25, 1.5, 1.75, 2],
    defaultSpeed: 1,
    keyboard: true,
    remember: true,
    captionsAuto: true,
    logo: null,
    transcript: { enabled: true, layout: 'below', open: false },
    sticky: { enabled: true, position: 'bottom-right', onlyPlaying: true, mobile: 'bottom', breakpoint: 600 },
  };
  const s = cfg.settings || {};
  VCP.settings = Object.assign({}, defaultSettings, s, {
    controls: Object.assign({}, defaultSettings.controls, s.controls || {}),
    transcript: Object.assign({}, defaultSettings.transcript, s.transcript || {}),
    sticky: Object.assign({}, defaultSettings.sticky, s.sticky || {}),
  });

  const i18n = cfg.i18n || {};
  /**
   * Translate: VCP.t('Play'), VCP.t('Speed %s', x) or VCP.t('%1$s of %2$s', a, b).
   * Numbered placeholders let translators reorder values.
   */
  VCP.t = function (text) {
    const args = Array.prototype.slice.call(arguments, 1).map(String);
    let out = Object.prototype.hasOwnProperty.call(i18n, text) ? i18n[text] : text;
    out = out.replace(/%(\d+)\$s/g, (m, n) => (args[Number(n) - 1] !== undefined ? args[Number(n) - 1] : m));
    let next = 0;
    return out.replace(/%s/g, (m) => (next < args.length ? args[next++] : m));
  };

  // ------------------------------------------------------------------
  // Module registry
  // ------------------------------------------------------------------
  VCP.modules = [];
  VCP.use = function (name, setup) { VCP.modules.push({ name, setup }); };

  // ------------------------------------------------------------------
  // Helpers
  // ------------------------------------------------------------------
  const util = (VCP.util = {});

  util.clamp = (n, min, max) => Math.min(max, Math.max(min, n));

  util.formatTime = function (seconds) {
    if (!Number.isFinite(seconds) || seconds < 0) seconds = 0;
    const total = Math.floor(seconds);
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const sec = total % 60;
    return h > 0
      ? h + ':' + String(m).padStart(2, '0') + ':' + String(sec).padStart(2, '0')
      : m + ':' + String(sec).padStart(2, '0');
  };

  /** el('button', {class: 'x', type: 'button', 'aria-label': 'Play'}, [children]) */
  util.el = function (tag, attrs, children) {
    const node = d.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach((key) => {
        const value = attrs[key];
        if (value === null || value === undefined || value === false) return;
        if (key === 'class') node.className = value;
        else if (key === 'text') node.textContent = value;
        else if (key === 'html') node.innerHTML = value; // only ever used with our own SVG icons
        else node.setAttribute(key, value === true ? '' : String(value));
      });
    }
    (children || []).forEach((child) => {
      if (child === null || child === undefined || child === false) return;
      node.appendChild(typeof child === 'string' ? d.createTextNode(child) : child);
    });
    return node;
  };

  util.onIdle = (fn) => ('requestIdleCallback' in w ? w.requestIdleCallback(fn, { timeout: 2000 }) : setTimeout(fn, 200));

  util.debounce = function (fn, ms) {
    let timer;
    return function () {
      const args = arguments;
      clearTimeout(timer);
      timer = setTimeout(() => fn.apply(this, args), ms);
    };
  };

  /** Lower-case, accent-insensitive text for searching ("Café" ~ "cafe"). */
  util.fold = function (text) {
    let out = String(text || '').toLowerCase();
    try { out = out.normalize('NFD').replace(/[̀-ͯ]/g, ''); } catch (e) {}
    return out;
  };

  let uidCounter = 0;
  util.uid = (prefix) => (prefix || 'vcp') + '-' + (++uidCounter) + '-' + Math.random().toString(36).slice(2, 7);

  // ------------------------------------------------------------------
  // Per-viewer preferences (volume, speed, subtitle language, theater).
  // Browser storage can be unavailable (private mode, blocked cookies):
  // every access is guarded and the player works without it.
  // ------------------------------------------------------------------
  const PREF_KEY = 'vidcellar-player-prefs';
  let prefCache = null;
  VCP.prefs = {
    get(key, fallback) {
      if (!VCP.settings.remember) return fallback;
      if (prefCache === null) {
        try { prefCache = JSON.parse(w.localStorage.getItem(PREF_KEY) || '{}') || {}; } catch (e) { prefCache = {}; }
      }
      return Object.prototype.hasOwnProperty.call(prefCache, key) ? prefCache[key] : fallback;
    },
    set(key, value) {
      if (!VCP.settings.remember) return;
      if (prefCache === null) VCP.prefs.get(key);
      prefCache[key] = value;
      try { w.localStorage.setItem(PREF_KEY, JSON.stringify(prefCache)); } catch (e) {}
    },
  };

  // ------------------------------------------------------------------
  // Icons: inline SVG, inherit currentColor (= --vcp-accent).
  // ------------------------------------------------------------------
  const P = {
    play: 'M8 5.14v13.72a1 1 0 0 0 1.5.86l11-6.86a1 1 0 0 0 0-1.72l-11-6.86A1 1 0 0 0 8 5.14z',
    pause: 'M6 5h4v14H6zm8 0h4v14h-4z',
    replay: 'M12 5V2L7 6l5 4V7a6 6 0 1 1-6 6H4a8 8 0 1 0 8-8z',
    volumeHigh: 'M3 9v6h4l5 5V4L7 9H3zm13.5 3A4.5 4.5 0 0 0 14 8v8a4.47 4.47 0 0 0 2.5-4zM14 3.23v2.06a7 7 0 0 1 0 13.42v2.06a9 9 0 0 0 0-17.54z',
    volumeLow: 'M3 9v6h4l5 5V4L7 9H3zm13.5 3A4.5 4.5 0 0 0 14 8v8a4.47 4.47 0 0 0 2.5-4z',
    volumeMute: 'M16.5 12A4.5 4.5 0 0 0 14 8v2.18l2.45 2.45c.03-.2.05-.41.05-.63zM19 12c0 .94-.2 1.82-.54 2.64l1.51 1.51A8.8 8.8 0 0 0 21 12a9 9 0 0 0-7-8.77v2.06A7 7 0 0 1 19 12zM4.27 3 3 4.27 7.73 9H3v6h4l5 5v-6.73l4.25 4.25c-.67.52-1.42.93-2.25 1.18v2.06a9 9 0 0 0 3.69-1.81L19.73 21 21 19.73l-9-9L4.27 3zM12 4 9.91 6.09 12 8.18V4z',
    settings: 'M19.43 12.98c.04-.32.07-.64.07-.98s-.03-.66-.07-.98l2.11-1.65a.5.5 0 0 0 .12-.64l-2-3.46a.5.5 0 0 0-.61-.22l-2.49 1a7.3 7.3 0 0 0-1.69-.98l-.38-2.65A.49.49 0 0 0 14 2h-4a.49.49 0 0 0-.49.42l-.38 2.65c-.61.25-1.17.59-1.69.98l-2.49-1a.5.5 0 0 0-.61.22l-2 3.46a.49.49 0 0 0 .12.64l2.11 1.65c-.04.32-.07.65-.07.98s.03.66.07.98l-2.11 1.65a.5.5 0 0 0-.12.64l2 3.46c.12.22.39.3.61.22l2.49-1c.52.4 1.08.73 1.69.98l.38 2.65c.03.24.24.42.49.42h4c.25 0 .46-.18.49-.42l.38-2.65c.61-.25 1.17-.59 1.69-.98l2.49 1c.23.09.49 0 .61-.22l2-3.46a.5.5 0 0 0-.12-.64l-2.11-1.65zM12 15.5a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7z',
    fullscreen: 'M7 14H5v5h5v-2H7v-3zm-2-4h2V7h3V5H5v5zm12 7h-3v2h5v-5h-2v3zM14 5v2h3v3h2V5h-5z',
    fullscreenExit: 'M5 16h3v3h2v-5H5v2zm3-8H5v2h5V5H8v3zm6 11h2v-3h3v-2h-5v5zm2-11V5h-2v5h5V8h-3z',
    pip: 'M19 11h-8v6h8v-6zm4 8V4.98C23 3.88 22.1 3 21 3H3c-1.1 0-2 .88-2 1.98V19c0 1.1.9 2 2 2h18c1.1 0 2-.9 2-2zm-2 .02H3V4.97h18v14.05z',
    theater: 'M19 7H5c-1.1 0-2 .9-2 2v6c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V9c0-1.1-.9-2-2-2zm0 8H5V9h14v6z',
    theaterExit: 'M19 6H5c-1.1 0-2 .9-2 2v8c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2zm0 10H5V8h14v8zm-8-6.5h2v5h-2z',
    cc: 'M19 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h14c1.1 0 2-.9 2-2V6a2 2 0 0 0-2-2zm-8 7H9.5v-.5h-2v3h2V13H11v1c0 .55-.45 1-1 1H7c-.55 0-1-.45-1-1v-4c0-.55.45-1 1-1h3c.55 0 1 .45 1 1v1zm7 0h-1.5v-.5h-2v3h2V13H18v1c0 .55-.45 1-1 1h-3c-.55 0-1-.45-1-1v-4c0-.55.45-1 1-1h3c.55 0 1 .45 1 1v1z',
    transcript: 'M4 6h16v2H4zm0 5h16v2H4zm0 5h10v2H4z',
    chevronRight: 'M10 6 8.59 7.41 13.17 12l-4.58 4.59L10 18l6-6z',
    chevronLeft: 'M15.41 7.41 14 6l-6 6 6 6 1.41-1.41L10.83 12z',
    check: 'M9 16.17 4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z',
    close: 'M19 6.41 17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z',
    restore: 'M19 19H5V5h7V3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14c1.1 0 2-.9 2-2v-7h-2v7zM14 3v2h3.59l-9.83 9.83 1.41 1.41L19 6.41V10h2V3h-7z',
    speed: 'M20.38 8.57l-1.23 1.85a8 8 0 0 1-.22 7.58H5.07A8 8 0 0 1 15.58 6.85l1.85-1.23A10 10 0 0 0 3.35 19a2 2 0 0 0 1.72 1h13.85a2 2 0 0 0 1.74-1 10 10 0 0 0-.27-10.44zm-9.79 6.84a2 2 0 0 0 2.83 0l5.66-8.49-8.49 5.66a2 2 0 0 0 0 2.83z',
    quality: 'M3 17v2h6v-2H3zM3 5v2h10V5H3zm10 16v-2h8v-2h-8v-2h-2v6h2zM7 9v2H3v2h4v2h2V9H7zm14 4v-2H11v2h10zm-6-4h2V7h4V5h-4V3h-2v6z',
    audio: 'M12 3a9 9 0 0 0-9 9v7c0 1.1.9 2 2 2h3v-8H5v-1a7 7 0 0 1 14 0v1h-3v8h3c1.1 0 2-.9 2-2v-7a9 9 0 0 0-9-9z',
    chapters: 'M3 13h2v-2H3v2zm0 4h2v-2H3v2zm0-8h2V7H3v2zm4 4h14v-2H7v2zm0 4h14v-2H7v2zM7 7v2h14V7H7z',
    search: 'M15.5 14h-.79l-.28-.27A6.47 6.47 0 0 0 16 9.5 6.5 6.5 0 1 0 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z',
    up: 'M7.41 15.41 12 10.83l4.59 4.58L18 14l-6-6-6 6z',
    down: 'M7.41 8.59 12 13.17l4.59-4.58L18 10l-6 6-6-6z',
  };
  VCP.icon = function (name) {
    return '<svg class="vcp-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="' + (P[name] || '') + '"/></svg>';
  };

  /** Small event emitter mixed into Player. */
  VCP.Emitter = class {
    constructor() { this._ev = {}; }
    on(type, fn) { (this._ev[type] = this._ev[type] || []).push(fn); return this; }
    off(type, fn) { this._ev[type] = (this._ev[type] || []).filter((f) => f !== fn); return this; }
    emit(type, data) {
      (this._ev[type] || []).slice().forEach((fn) => {
        try { fn.call(this, data); } catch (e) { if (w.console) w.console.error('[VidCellar]', e); }
      });
    }
  };
})(window, document);
