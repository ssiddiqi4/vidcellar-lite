/*! VidCellar Player 2.0 — built from assets/js/player/src by tools/build-player.js. GPLv2 or later. */

/* ---- 00-core.js ---- */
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

/* ---- 10-vtt.js ---- */
/**
 * VidCellar Player — WebVTT parser and loader.
 *
 * One parser feeds three features: subtitles, chapters and the transcript.
 * Parsing ourselves (instead of relying on <track>.cues) means cues are
 * available before playback starts, behave the same in every browser and
 * can be searched.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w) {
  'use strict';
  const VCP = w.VidCellarPlayer;

  const TIME = /^(?:(\d+):)?([0-5]?\d):([0-5]\d)[.,](\d{1,3})$/;
  const ENTITIES = { '&amp;': '&', '&lt;': '<', '&gt;': '>', '&nbsp;': ' ', '&lrm;': '‎', '&rlm;': '‏', '&quot;': '"', '&#39;': "'", '&apos;': "'" };

  function parseTime(text) {
    const m = TIME.exec(String(text).trim());
    if (!m) return NaN;
    return (Number(m[1] || 0) * 3600) + (Number(m[2]) * 60) + Number(m[3]) + Number((m[4] + '00').slice(0, 3)) / 1000;
  }

  /**
   * Strip cue markup to plain text. Keeps line breaks. Returns the first
   * voice (<v Speaker>) separately so the transcript can show speakers.
   */
  function cleanText(raw) {
    let voice = '';
    const vm = /<v(?:\.[^\s>]+)*\s+([^>]+)>/.exec(raw);
    if (vm) voice = vm[1].trim();
    const text = raw
      .replace(/<\d{2}:[\d:.]+>/g, '')        // karaoke timestamps
      .replace(/<rt>[\s\S]*?<\/rt>/g, '')     // ruby annotations
      .replace(/<\/?[^>]+>/g, '')             // any other tag
      .replace(/&(amp|lt|gt|nbsp|lrm|rlm|quot|#39|apos);/g, (e) => ENTITIES[e] || e)
      .replace(/[ \t]+\n/g, '\n')
      .trim();
    return { text, voice };
  }

  /**
   * @param {string} source WebVTT document.
   * @returns {{start:number,end:number,text:string,voice:string,id:string}[]}
   */
  function parse(source) {
    const text = String(source || '').replace(/^﻿/, '').replace(/\r\n?/g, '\n');
    if (!/^WEBVTT(?:[ \t]|\n|$)/.test(text)) {
      throw new Error('Not a WebVTT file');
    }
    const blocks = text.split(/\n{2,}/);
    const cues = [];
    for (let b = 1; b < blocks.length; b++) {
      const lines = blocks[b].split('\n').filter((l, i, all) => !(i === all.length - 1 && l === ''));
      if (!lines.length) continue;
      if (/^(NOTE|STYLE|REGION)(\s|$)/.test(lines[0])) continue;
      let i = 0;
      let id = '';
      if (lines[0].indexOf('-->') === -1) {
        id = lines[0].trim();
        i = 1;
      }
      if (!lines[i] || lines[i].indexOf('-->') === -1) continue;
      const parts = lines[i].split('-->');
      const start = parseTime(parts[0]);
      const end = parseTime(String(parts[1]).trim().split(/\s+/)[0]);
      if (!Number.isFinite(start) || !Number.isFinite(end) || end < start) continue;
      const cleaned = cleanText(lines.slice(i + 1).join('\n'));
      cues.push({ start, end, text: cleaned.text, voice: cleaned.voice, id });
    }
    cues.sort((a, b) => a.start - b.start || a.end - b.end);
    return cues;
  }

  /**
   * Active cues at `time`. Binary search for the last cue that starts at or
   * before `time`, then walk back over overlapping cues.
   */
  function activeAt(cues, time) {
    let lo = 0;
    let hi = cues.length - 1;
    let idx = -1;
    while (lo <= hi) {
      const mid = (lo + hi) >> 1;
      if (cues[mid].start <= time) { idx = mid; lo = mid + 1; } else { hi = mid - 1; }
    }
    const out = [];
    for (let i = idx, guard = 0; i >= 0 && guard < 50; i--, guard++) {
      if (cues[i].end > time) out.unshift(cues[i]);
    }
    return out;
  }

  /** Index of the cue to highlight in the transcript (last started cue). */
  function indexAt(cues, time) {
    let lo = 0;
    let hi = cues.length - 1;
    let idx = -1;
    while (lo <= hi) {
      const mid = (lo + hi) >> 1;
      if (cues[mid].start <= time + 0.05) { idx = mid; lo = mid + 1; } else { hi = mid - 1; }
    }
    return idx;
  }

  const cache = new Map();
  function load(url) {
    if (!url) return Promise.reject(new Error('No URL'));
    if (!cache.has(url)) {
      const p = fetch(url, { credentials: 'same-origin' })
        .then((r) => {
          if (!r.ok) throw new Error('HTTP ' + r.status);
          return r.text();
        })
        .then(parse)
        .catch((err) => {
          cache.delete(url); // allow retry later
          throw err;
        });
      cache.set(url, p);
    }
    return cache.get(url);
  }

  VCP.vtt = { parse, parseTime, activeAt, indexAt, load };
})(window);

/* ---- 15-secure.js ---- */
/**
 * VidCellar Player — protected playback sessions (2.2).
 *
 * Protected players carry no stream URL in the page. On activation:
 *
 *   1. POST /wp-json/vidcellar/v1/stream/session {video_id, native}
 *        → {token, expires, refreshIn, hls, mp4, watermark, pip}
 *        → 401/403 {paywall}: the player shows the paywall card instead.
 *   2. Every request hls.js makes (playlists, AES-128 keys, segments) goes
 *      through xhrSetup, which swaps the `vc_tk` parameter for the newest
 *      token, so a session outlives any single token.
 *   3. The token is refreshed at half-life. Each refresh re-runs the access
 *      check on the server: a cancelled membership ends playback within one
 *      token lifetime.
 *
 * A stale REST nonce (cached page) is renewed once through admin-ajax
 * (?action=rest-nonce) before giving up.
 *
 * Emits on the player: 'secure' (session payload), 'locked' (paywall data).
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;

  function post(conf, body, extraHeaders) {
    const headers = Object.assign({ 'Content-Type': 'application/json' }, extraHeaders || {});
    if (conf.nonce) headers['X-WP-Nonce'] = conf.nonce;
    return fetch(conf.session, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers,
      body: JSON.stringify(body),
    }).then((res) => res.json().catch(() => ({})).then((json) => ({ status: res.status, json })));
  }

  function renewNonce(conf) {
    if (!conf.nonceUrl) return Promise.resolve(false);
    return fetch(conf.nonceUrl, { credentials: 'same-origin', cache: 'no-store' })
      .then((r) => (r.ok ? r.text() : ''))
      .then((text) => {
        const nonce = String(text || '').trim();
        if (/^[a-f0-9]{6,20}$/i.test(nonce)) { conf.nonce = nonce; return true; }
        return false;
      })
      .catch(() => false);
  }

  /** Request a session; resolves with the payload or rejects with {locked, paywall}. */
  function request(player, refresh) {
    const conf = player.conf.secure;
    const body = { video_id: player.conf.id, native: !!player._vcpNative, refresh: !!refresh };
    const headers = refresh && player.secure && player.secure.session ? { 'X-VidCellar-Session': player.secure.session } : null;
    const attempt = (retried) => post(conf, body, headers).then(({ status, json }) => {
      if (status === 200 && json && json.ok) return json;
      if (status === 403 && json && json.code === 'rest_cookie_invalid_nonce' && !retried) {
        return renewNonce(conf).then((ok) => (ok ? attempt(true) : Promise.reject({ error: true, message: json.message })));
      }
      if ((status === 401 || status === 403) && json && json.code === 'vc_locked') {
        return Promise.reject({ locked: true, paywall: json.paywall || {}, reason: json.reason || '' });
      }
      return Promise.reject({ error: true, status, message: (json && json.message) || '' });
    });
    return attempt(false);
  }

  function schedule(player) {
    clearTimeout(player._vcpRefreshTimer);
    const s = player.secure;
    if (!s || player._vcpNative) return; // native HLS got a whole-video lifetime
    const ms = Math.max(20, Number(s.refreshIn) || 300) * 1000;
    player._vcpRefreshTimer = setTimeout(() => refresh(player), ms);
  }

  function refresh(player) {
    if (player._vcpDestroyed) return Promise.resolve();
    return request(player, true).then((json) => {
      player.secure = Object.assign({}, player.secure, json, { session: player.secure.session || json.session });
      player.emit('securerefresh', player.secure);
      schedule(player);
    }).catch((err) => {
      if (err && err.locked) {
        lock(player, err.paywall);
        return;
      }
      // Network hiccup: try again soon, well before the old token expires.
      clearTimeout(player._vcpRefreshTimer);
      player._vcpRefreshTimer = setTimeout(() => refresh(player), 15000);
    });
  }

  /** Replace vc_tk in one of our URLs with the current token. */
  function rewrite(player, url) {
    const s = player.secure;
    if (!s || !s.token || typeof url !== 'string') return url;
    const param = s.param || 'vc_tk';
    const re = new RegExp('([?&])' + param + '=[^&#]*');
    if (!re.test(url)) return url;
    return url.replace(re, '$1' + param + '=' + encodeURIComponent(s.token));
  }

  /** Show the paywall card over the player (access ended or never existed). */
  function lock(player, paywall) {
    player._vcpLocked = true;
    try { player.video.pause(); } catch (e) {}
    if (player.hls) { try { player.hls.destroy(); } catch (e) {} player.hls = null; }
    try { player.video.removeAttribute('src'); player.video.load(); } catch (e) {}
    VCP.renderPaywall(player.root, paywall || {});
    player.root.classList.add('vcp-locked');
    player.emit('locked', paywall || {});
  }

  /**
   * Called by source.attach() before choosing a source.
   * Resolves once player.conf.hls / .mp4 hold signed URLs.
   */
  function open(player) {
    player._vcpNative = !!VCP.source.useNativeHls();
    return request(player, false).then((json) => {
      player.secure = json;
      player.conf.hls = json.hls || '';
      player.conf.mp4 = json.mp4 || '';
      player.emit('secure', json);
      schedule(player);
      player.on('destroy', () => { player._vcpDestroyed = true; clearTimeout(player._vcpRefreshTimer); });
      return json;
    }, (err) => {
      if (err && err.locked) lock(player, err.paywall);
      return Promise.reject(err);
    });
  }

  /** Paywall card markup (also used for server-rendered cards' look). */
  VCP.renderPaywall = function (root, data) {
    const el = VCP.util.el;
    const old = root.querySelector('.vc-paywall');
    if (old) old.remove();
    const titleId = VCP.util.uid('vc-paywall');
    const actions = (data.actions || []).filter((a) => a && a.url && /^(https?:)?\/\//i.test(a.url) || (a && a.url && a.url.charAt(0) === '/'));
    const card = el('div', { class: 'vc-paywall__card', role: 'group', 'aria-labelledby': titleId }, [
      el('span', { class: 'vc-paywall__icon', 'aria-hidden': 'true', html: '<svg viewBox="0 0 24 24" width="28" height="28" focusable="false"><path fill="currentColor" d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm-3 8V7a3 3 0 0 1 6 0v3H9zm3 4a2 2 0 0 1 1 3.73V19h-2v-1.27A2 2 0 0 1 12 14z"/></svg>' }),
      el('h3', { class: 'vc-paywall__title', id: titleId, text: data.title || '' }),
      el('p', { class: 'vc-paywall__message', text: data.message || '' }),
      actions.length ? el('div', { class: 'vc-paywall__actions' }, actions.map((a) => el('a', { class: 'vc-paywall__btn' + (a.primary ? ' vc-paywall__btn--primary' : ''), href: a.url, text: a.label || '' }))) : null,
    ]);
    const wrap = el('div', { class: 'vc-paywall vc-paywall--overlay', 'data-reason': data.reason || '' }, [
      data.poster ? el('img', { class: 'vc-paywall__bg', src: data.poster, alt: '', decoding: 'async' }) : null,
      el('div', { class: 'vc-paywall__scrim', 'aria-hidden': 'true' }),
      card,
    ]);
    root.appendChild(wrap);
    const first = wrap.querySelector('a');
    if (first) { try { first.focus({ preventScroll: true }); } catch (e) {} }
    return wrap;
  };

  VCP.secure = { open, refresh, rewrite, lock };
})(window, document);

/* ---- 20-source.js ---- */
/**
 * VidCellar Player — source selection and adaptive streaming.
 *
 *   native HLS (Safari/iOS)  → video.src = master, OS-managed ABR, "Auto" only
 *   MSE + H.264 (Chrome/FF)  → hls.js (lazy-loaded), manual quality levels
 *   anything else / failure  → progressive MP4 at the same position
 *
 * Emits on the player:
 *   'qualities'     [{index, height, label, bitrate}] (empty = no menu)
 *   'qualitychange' {auto:boolean, index:number, label:string}
 *   'audiotracks'   [{index, label, lang}] from the HLS manifest
 *   'sourcemode'    'native-hls' | 'hls.js' | 'mp4'
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const HLS_MIME = 'application/vnd.apple.mpegurl';

  let hlsLibPromise = null;
  let hlsPrefetched = false;
  let nativeHlsCache = null;

  // A detached element is a free capability probe: never inserted, no src.
  function supportsNativeHls() {
    if (nativeHlsCache === null) nativeHlsCache = !!d.createElement('video').canPlayType(HLS_MIME);
    return nativeHlsCache;
  }

  // MSE alone is not enough: some Chromium builds lack H.264/AAC.
  function supportsMse() {
    const MSE = w.ManagedMediaSource || w.MediaSource || w.WebKitMediaSource;
    if (!MSE || typeof MSE.isTypeSupported !== 'function') return false;
    return MSE.isTypeSupported('video/mp4; codecs="avc1.4d401f,mp4a.40.2"');
  }

  // Apple WebKit (Safari, every iOS browser) gets the OS HLS player: AirPlay,
  // iOS fullscreen and power-efficient decoding. Everyone else with MSE gets
  // hls.js. Recent Chrome/Edge also answer canPlayType(HLS) with "maybe",
  // but their built-in HLS player cannot start these signed fMP4 streams
  // (it stalls at 0:00), so canPlayType alone must not pick native there.
  function isAppleWebKit() {
    const nav = w.navigator || {};
    return (/Apple/i.test(nav.vendor || '') && !/CriOS|FxiOS|EdgiOS/i.test(nav.userAgent || '')) || /iP(hone|ad|od)/.test(nav.userAgent || '');
  }

  function useNativeHls() {
    if (!supportsNativeHls()) return false;
    if (isAppleWebKit()) return true;
    return !(supportsMse() && VCP.config.hlsLib);
  }

  function needsHlsJs(conf) {
    return !!(conf && conf.hls) && !useNativeHls() && supportsMse() && !!VCP.config.hlsLib;
  }

  function prefetchHlsJs() {
    if (hlsPrefetched || w.Hls || !VCP.config.hlsLib) return;
    hlsPrefetched = true;
    const link = d.createElement('link');
    link.rel = 'prefetch';
    link.as = 'script';
    link.href = VCP.config.hlsLib;
    d.head.appendChild(link);
  }

  function loadHlsJs() {
    if (w.Hls) return Promise.resolve(w.Hls);
    if (hlsLibPromise) return hlsLibPromise;
    hlsLibPromise = new Promise((resolve, reject) => {
      const script = d.createElement('script');
      script.src = VCP.config.hlsLib;
      script.async = true;
      script.onload = () => (w.Hls ? resolve(w.Hls) : reject(new Error('hls.js did not initialise')));
      script.onerror = () => { hlsLibPromise = null; reject(new Error('hls.js failed to load')); };
      d.head.appendChild(script);
    });
    return hlsLibPromise;
  }

  function seekWhenReady(video, time) {
    if (!time) return;
    const apply = () => { try { video.currentTime = time; } catch (e) {} };
    if (video.readyState >= 1) apply();
    else video.addEventListener('loadedmetadata', apply, { once: true });
  }

  function levelLabel(level) {
    const h = Math.min(level.height || 0, level.width || level.height || 0) || level.height || 0;
    if (!h) return Math.round((level.bitrate || 0) / 1000) + ' kbps';
    return h + 'p';
  }

  /**
   * Attach the best source to player.video. Resolves with the mode used.
   */
  function attach(player) {
    // 2.2: protected players fetch signed URLs first (see 15-secure.js).
    if (player.conf.secure && VCP.secure && !player.secure) {
      return VCP.secure.open(player).then(() => attachSource(player));
    }
    return attachSource(player);
  }

  function attachSource(player) {
    const video = player.video;
    const hlsUrl = player.conf.hls || '';
    const mp4Url = player.conf.mp4 || '';
    // A protected local HLS session supplies a second, clean-path master
    // URL. It carries the same short-lived token and is only tried after the
    // configured route fails, which helps hosts/proxies that mishandle media
    // bytes served from the site-root query URL.
    const alternateHlsUrl = () => (player.secure && player.secure.hlsFallback) || '';

    const useMp4 = (resumeAt) => {
      // A play() rejection can arrive before hls.js reports a fatal MSE or
      // codec error on Chromium. Make the progressive fallback available to
      // the player UI for that case, and detach the MSE pipeline before
      // assigning the normal <video> source.
      if (player.hls) {
        try { player.hls.destroy(); } catch (e) {}
        player.hls = null;
      }
      player.sourceMode = 'mp4';
      player.emit('sourcemode', 'mp4');
      player.emit('qualities', []);
      player.emit('audiotracks', []);
      if (!mp4Url) return Promise.reject(new Error('No playable source.'));
      if (player.conf.secure && VCP.secure && !player._vcpMp4Recovery) {
        // The browser keeps re-requesting byte ranges from this signed URL.
        // If one is refused (link expired, network changed), renew the
        // session once a minute at most and resume where playback stopped.
        let lastMp4Refresh = 0;
        player._vcpMp4Recovery = (event) => {
          if (player.sourceMode !== 'mp4' || player._vcpLocked) return;
          if (!video.error || video.error.code !== 2) return; // MEDIA_ERR_NETWORK only
          if (Date.now() - lastMp4Refresh < 60000) return;
          lastMp4Refresh = Date.now();
          event.stopImmediatePropagation();
          const t = video.currentTime || 0;
          const failed = video.currentSrc || video.src;
          const wasPlaying = !video.paused;
          VCP.secure.refresh(player).then(() => {
            const next = player.secure && player.secure.mp4;
            if (player._vcpLocked || !next || next === failed) return;
            player.conf.mp4 = next;
            video.src = next;
            seekWhenReady(video, t);
            if (wasPlaying) video.play().catch(() => {});
          });
        };
        video.addEventListener('error', player._vcpMp4Recovery, true);
      }
      video.src = player.conf.mp4 || mp4Url;
      seekWhenReady(video, resumeAt);
      return Promise.resolve('mp4');
    };
    player.fallbackToMp4 = useMp4;

    if (!hlsUrl) return useMp4(0);

    if (useNativeHls()) {
      player.sourceMode = 'native-hls';
      let lastNativeRefresh = 0;
      let nativeAlternateTried = false;
      let nativeStartupWatchdog = 0;
      const clearNativeStartupWatchdog = () => {
        if (nativeStartupWatchdog) clearTimeout(nativeStartupWatchdog);
        nativeStartupWatchdog = 0;
      };
      const tryNativeAlternate = (resumeAt, wasPlaying) => {
        const alternate = alternateHlsUrl();
        if (nativeAlternateTried || !alternate || alternate === video.currentSrc || alternate === video.src) return false;
        nativeAlternateTried = true;
        clearNativeStartupWatchdog();
        video.src = alternate;
        seekWhenReady(video, resumeAt);
        if (wasPlaying) video.play().catch(() => {});
        // Native HLS may leave an unreachable fragment in the loading state
        // without dispatching error. Do not let that retain the player at
        // 0:00 forever after the clean-path retry either.
        nativeStartupWatchdog = setTimeout(() => {
          if (video.readyState < 2 && !video.paused && player.sourceMode === 'native-hls') {
            useMp4(video.currentTime || 0).then(() => { if (wasPlaying) video.play().catch(() => {}); }).catch(() => {});
          }
        }, 12000);
        return true;
      };
      const onNativeError = (event) => {
        if (player.sourceMode !== 'native-hls' || player._vcpLocked) return;
        // Capture listener: at the target, capture listeners run before the
        // UI's (bubble) error handler, so the viewer never sees an error box.
        event.stopImmediatePropagation();
        const t = video.currentTime || 0;
        const wasPlaying = !video.paused;
        if (tryNativeAlternate(t, wasPlaying)) return;
        // Protected stream: an expired link is renewed once a minute at most
        // (fresh session = fresh signed master) and resumes where it stopped.
        if (player.conf.secure && VCP.secure && Date.now() - lastNativeRefresh > 60000) {
          lastNativeRefresh = Date.now();
          player.secure = null;
          VCP.secure.open(player).then(() => {
            video.src = player.conf.hls || player.conf.mp4;
            seekWhenReady(video, t);
            if (wasPlaying) video.play().catch(() => {});
          }).catch(() => {});
          return;
        }
        useMp4(t).then(() => { if (wasPlaying) video.play().catch(() => {}); });
      };
      video.addEventListener('error', onNativeError, true);
      video.addEventListener('loadeddata', clearNativeStartupWatchdog, { once: true });
      video.src = hlsUrl;
      nativeStartupWatchdog = setTimeout(() => {
        if (video.readyState < 2 && !video.paused && player.sourceMode === 'native-hls') {
          const wasPlaying = !video.paused;
          if (!tryNativeAlternate(video.currentTime || 0, wasPlaying)) {
            useMp4(video.currentTime || 0).then(() => { if (wasPlaying) video.play().catch(() => {}); }).catch(() => {});
          }
        }
      }, 12000);
      player.on('destroy', clearNativeStartupWatchdog);
      player.emit('sourcemode', 'native-hls');
      // The OS picks renditions; there is nothing to choose manually.
      player.emit('qualities', []);
      player.emit('qualitychange', { auto: true, index: -1, label: VCP.t('Auto') });
      return Promise.resolve('native-hls');
    }

    if (!supportsMse()) return useMp4(0);

    return loadHlsJs().then((Hls) => new Promise((resolve) => {
      if (!Hls.isSupported()) { resolve(useMp4(0)); return; }

      const hls = new Hls({
        capLevelToPlayerSize: true, // Auto never fetches 1080p into a 400px player
        // Start with the smallest rendition so the first frame is available
        // promptly even before hls.js has measured the viewer's bandwidth.
        // Automatic ABR still takes over immediately afterwards and fills the
        // look-ahead buffer in the background.
        startLevel: 0,
        maxBufferLength: 30,
        maxMaxBufferLength: 60,
        backBufferLength: 30,
        // Loading timeouts/retries stay at hls.js defaults. In hls.js 1.6+
        // fragLoadingTimeOut caps the WHOLE segment download, so a short
        // value made every segment on a slow connection or busy PHP host
        // fail (Firefox included) and dropped playback.
        enableWorker: true,
        renderTextTracksNatively: false,
        // Protected streams: every playlist, key and segment request carries
        // the newest signed token (tokens are refreshed in the background).
        xhrSetup: player.secure ? (xhr, url) => {
          const next = VCP.secure.rewrite(player, url);
          if (next !== url) xhr.open('GET', next, true);
        } : undefined,
      });
      player.hls = hls;
      player.sourceMode = 'hls.js';

      let settled = false;
      const settle = (value) => { if (!settled) { settled = true; resolve(value); } };
      let networkRetries = 0;
      let mediaRecoveries = 0;
      let lastTokenRefresh = 0;
      let alternateHlsTried = false;
      let activeHlsUrl = hlsUrl;
      let watchdog = 0;
      let fragLoaded = false;

      // Only while nothing has played yet: once one segment arrived the
      // primary route works, and switching routes mid-playback can land on
      // /vcstream/ URLs the web server does not route to WordPress.
      const tryAlternateHls = () => {
        const alternate = alternateHlsUrl();
        if (fragLoaded || alternateHlsTried || !alternate || alternate === activeHlsUrl) return false;
        alternateHlsTried = true;
        activeHlsUrl = alternate;
        networkRetries = 0;
        clearTimeout(watchdog);
        hls.stopLoad();
        hls.loadSource(alternate);
        hls.startLoad();
        watchdog = setTimeout(() => {
          if (!fragLoaded) giveUp();
        }, 15000);
        return true;
      };

      const giveUp = () => {
        clearTimeout(watchdog);
        const t = video.currentTime || 0;
        const wasPlaying = !video.paused;
        hls.destroy();
        player.hls = null;
        const fallback = useMp4(t).then((mode) => { if (wasPlaying) video.play().catch(() => {}); return mode; });
        if (settled) {
          // Mid-playback failure with no MP4 (protected, encrypted-only video).
          fallback.catch(() => {
            if (player._vcpLocked) return;
            player.errorBox.textContent = VCP.t('Unable to play this video. Please refresh the page and try again.');
            player.errorBox.hidden = false;
          });
        }
        settle(fallback);
      };

      watchdog = setTimeout(() => { if (!settled) giveUp(); }, 12000);

      const publishLevels = () => {
        const levels = (hls.levels || []).map((level, index) => ({
          index,
          height: Math.min(level.height || 0, level.width || level.height || 0) || level.height || 0,
          bitrate: level.bitrate || 0,
          label: levelLabel(level),
        }));
        // Highest first, like every streaming site.
        levels.sort((a, b) => (b.height - a.height) || (b.bitrate - a.bitrate));
        player.emit('qualities', levels.length > 1 ? levels : []);
      };

      const publishAudio = () => {
        const tracks = (hls.audioTracks || []).map((t, index) => ({
          index,
          label: t.name || t.lang || (VCP.t('Track') + ' ' + (index + 1)),
          lang: t.lang || '',
        }));
        player.emit('audiotracks', tracks.length > 1 ? tracks : []);
      };

      hls.on(Hls.Events.MANIFEST_PARSED, () => {
        clearTimeout(watchdog);
        networkRetries = 0;
        player.emit('sourcemode', 'hls.js');
        publishLevels();
        publishAudio();
        player.emit('qualitychange', { auto: true, index: -1, label: VCP.t('Auto') });
        settle('hls.js');
      });

      hls.on(Hls.Events.AUDIO_TRACKS_UPDATED, publishAudio);
      hls.on(Hls.Events.AUDIO_TRACK_SWITCHED, (e, data) => player.emit('audiotrackchange', data.id));

      hls.on(Hls.Events.LEVEL_SWITCHED, (event, data) => {
        const level = hls.levels && hls.levels[data.level];
        const auto = hls.autoLevelEnabled;
        const label = level ? levelLabel(level) : '';
        player.emit('qualitychange', { auto, index: auto ? -1 : data.level, label: auto ? VCP.t('Auto') + (label ? ' (' + label + ')' : '') : label, current: label });
      });

      hls.on(Hls.Events.FRAG_LOADED, () => { networkRetries = 0; fragLoaded = true; });

      hls.on(Hls.Events.ERROR, (event, data) => {
        if (!data.fatal) return;
        if (data.type === Hls.ErrorTypes.NETWORK_ERROR) {
          const code = data.response && data.response.code;
          // Segment tokens expire; reloading the master mints fresh ones.
          if (code === 403 && Date.now() - lastTokenRefresh > 60000) {
            lastTokenRefresh = Date.now();
            const t = video.currentTime || 0;
            const reload = (url) => {
              hls.once(Hls.Events.MANIFEST_PARSED, () => { seekWhenReady(video, t); video.play().catch(() => {}); });
              hls.loadSource(url);
            };
            if (player.secure && VCP.secure) {
              // New session (re-checks access; may show the paywall).
              VCP.secure.refresh(player).then(() => {
                if (!player._vcpLocked) reload(VCP.secure.rewrite(player, activeHlsUrl || player.conf.hls || hlsUrl));
              });
            } else {
              reload(hlsUrl);
            }
            return;
          }
          // Prefer the equivalent clean URL after the HLS loader's own brief
          // retry. Repeating the same stalled root-query request only keeps
          // Chromium at 0:00 longer.
          if (tryAlternateHls()) return;
          if (networkRetries < 2) {
            networkRetries++;
            setTimeout(() => hls.startLoad(), 1000 * networkRetries);
            return;
          }
        } else if (data.type === Hls.ErrorTypes.MEDIA_ERROR && mediaRecoveries < 2) {
          mediaRecoveries++;
          if (mediaRecoveries === 2) hls.swapAudioCodec();
          hls.recoverMediaError();
          return;
        }
        giveUp();
      });

      hls.loadSource(activeHlsUrl);
      hls.attachMedia(video);
    })).catch(() => (player._vcpLocked ? Promise.reject(new Error('locked')) : useMp4(0)));
  }

  /** -1 = Auto. Immediate switch (flushes the buffer) for clear feedback. */
  function setQuality(player, index) {
    const hls = player.hls;
    if (!hls) return;
    if (index < 0) {
      hls.currentLevel = -1;
      hls.nextLevel = -1;
    } else {
      hls.currentLevel = index;
    }
    const level = index >= 0 && hls.levels[index];
    player.emit('qualitychange', { auto: index < 0, index, label: index < 0 ? VCP.t('Auto') : (level ? levelLabel(level) : '') });
  }

  VCP.source = { attach, setQuality, needsHlsJs, prefetchHlsJs, loadHlsJs, supportsNativeHls, useNativeHls };
})(window, document);

/* ---- 30-player.js ---- */
/**
 * VidCellar Player — the Player class: <video>, control bar, scrubber,
 * volume, time, keyboard, fullscreen, Picture-in-Picture and theater mode.
 *
 * Feature modules (menu, chapters, captions, audio, transcript, sticky,
 * branding, ads) plug in through:
 *   player.addButton({key, side, order, icon, label, onClick})
 *   player.addMenuPage({id, order, icon, label, valueLabel(), items(), select(value)})
 *   player.tipHooks.push((time) => 'text')     scrubber hover text
 *   player.beforePlay.push(async () => bool)   true = something else took over (ads)
 *   player.on('tick' | 'play' | 'pause' | 'duration' | 'theater' | 'fullscreen' | …)
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el, clamp, formatTime } = VCP.util;
  const t = VCP.t;

  VCP.instances = VCP.instances || [];

  const fsElement = () => d.fullscreenElement || d.webkitFullscreenElement || null;

  class Player extends VCP.Emitter {
    constructor(shell, root, conf) {
      super();
      this.shell = shell;
      this.root = root;
      this.conf = conf || {};
      this.S = VCP.settings;
      this.controls = Object.assign({}, this.S.controls);
      this.tipHooks = [];
      this.beforePlay = [];
      this.menuPages = [];
      this.hls = null;
      this.audioSink = null;
      this.sourceMode = '';
      this.disabled = false; // true while an ad plays
      this.state = {
        volume: clamp(Number(VCP.prefs.get('volume', 1)), 0, 1),
        muted: !!VCP.prefs.get('muted', false),
        speed: Number(VCP.prefs.get('speed', this.S.defaultSpeed)) || 1,
        theater: false,
      };
      if (this.S.speeds.indexOf(this.state.speed) === -1) this.state.speed = Number(this.S.defaultSpeed) || 1;

      this.buildVideo();
      this.buildUi();
      this.bindMedia();
      this.bindUi();
      if (this.S.keyboard) this.bindKeyboard();

      VCP.instances.push(this);
      root._vcp = this;
      if (shell) shell._vcp = this;
    }

    // ------------------------------------------------------------------
    // Construction
    // ------------------------------------------------------------------

    buildVideo() {
      const v = d.createElement('video');
      v.className = 'vcp-video';
      v.playsInline = true;
      v.setAttribute('playsinline', '');
      v.setAttribute('webkit-playsinline', '');
      v.preload = 'auto';
      v.controls = false;
      v.disableRemotePlayback = true;
      v.setAttribute('disableremoteplayback', '');
      v.setAttribute('controlslist', 'nodownload noremoteplayback');
      v.setAttribute('x-webkit-airplay', 'deny');
      v.setAttribute('tabindex', '-1');
      if (this.conf.poster) v.poster = this.conf.poster;
      this.video = v;
      this.root.insertBefore(v, this.root.firstChild);
    }

    buildUi() {
      const root = this.root;
      root.classList.add('vcp', 'vcp-paused', 'vcp-controls-visible');
      root.setAttribute('tabindex', '-1');
      root.setAttribute('role', 'region');
      root.setAttribute('aria-label', this.conf.title ? t('Video player: %s', this.conf.title) : t('Video player'));

      this.layers = el('div', { class: 'vcp-layers' });
      this.spinner = el('div', { class: 'vcp-spinner', 'aria-hidden': 'true' });
      this.errorBox = el('div', { class: 'vcp-error', role: 'alert', hidden: true });
      this.bigPlay = this.S.bigPlay && this.controls.play !== false
        ? el('button', { type: 'button', class: 'vcp-big-play', 'aria-label': t('Play'), html: VCP.icon('play') })
        : null;
      this.live = el('div', { class: 'vcp-sr-only', 'aria-live': 'polite' });

      this.bar = el('div', { class: 'vcp-bar' });
      this.left = el('div', { class: 'vcp-group vcp-group--left' });
      this.right = el('div', { class: 'vcp-group vcp-group--right' });
      const row = el('div', { class: 'vcp-row' }, [this.left, el('span', { class: 'vcp-spacer' }), this.right]);

      if (this.controls.progress !== false) {
        this.buildScrubber();
        this.bar.appendChild(this.scrubber);
      }
      this.bar.appendChild(row);

      [this.layers, this.spinner, this.bigPlay, this.errorBox, this.bar, this.live].forEach((n) => n && root.appendChild(n));

      this.playBtn = this.addButton({ key: 'play', side: 'left', order: 10, icon: 'play', label: t('Play'), onClick: () => this.toggle() });

      if (this.controls.volume !== false) {
        this.muteBtn = el('button', { type: 'button', class: 'vcp-btn vcp-btn--mute', 'aria-label': t('Mute'), html: VCP.icon('volumeHigh') });
        this.volumeRange = el('input', { type: 'range', class: 'vcp-volume-range', min: '0', max: '1', step: '0.05', 'aria-label': t('Volume') });
        const group = el('div', { class: 'vcp-volume', 'data-order': '20' }, [this.muteBtn, this.volumeRange]);
        this.insertOrdered(this.left, group);
        this.muteBtn.addEventListener('click', () => this.setMuted(!this.state.muted));
        this.volumeRange.addEventListener('input', () => {
          const v = Number(this.volumeRange.value);
          this.setVolume(v);
          if (v > 0 && this.state.muted) this.setMuted(false);
        });
      }

      if (this.controls.time !== false) {
        this.timeCur = el('span', { class: 'vcp-time-current', text: '0:00' });
        this.timeDur = el('span', { class: 'vcp-time-duration', text: '0:00' });
        this.insertOrdered(this.left, el('div', { class: 'vcp-time', 'data-order': '30' }, [this.timeCur, el('span', { class: 'vcp-time-sep', text: ' / ' }), this.timeDur]));
      }

      if (this.controls.pip !== false && this.pipSupported()) {
        this.pipBtn = this.addButton({ key: 'pip', side: 'right', order: 40, icon: 'pip', label: t('Picture-in-picture'), onClick: () => this.togglePip() });
      }
      if (this.controls.theater !== false && this.shell) {
        this.theaterBtn = this.addButton({ key: 'theater', side: 'right', order: 50, icon: 'theater', label: t('Theater mode'), onClick: () => this.toggleTheater()});
      }
      if (this.controls.fullscreen !== false) {
        this.fsBtn = this.addButton({ key: 'fullscreen', side: 'right', order: 60, icon: 'fullscreen', label: t('Fullscreen'), onClick: () => this.toggleFullscreen() });
      }

      this.applyVolume();
      this.renderVolume();
    }

    buildScrubber() {
      this.scrubFill = el('div', { class: 'vcp-scrub-fill' });
      this.scrubBuffer = el('div', { class: 'vcp-scrub-buffer' });
      this.scrubHover = el('div', { class: 'vcp-scrub-hover' });
      this.markers = el('div', { class: 'vcp-markers' });
      this.scrubThumb = el('div', { class: 'vcp-scrub-thumb' });
      this.tipTitle = el('span', { class: 'vcp-tip-title' });
      this.tipTime = el('span', { class: 'vcp-tip-time' });
      this.tip = el('div', { class: 'vcp-scrub-tip', 'aria-hidden': 'true' }, [this.tipTitle, this.tipTime]);
      this.scrubber = el('div', {
        class: 'vcp-scrubber',
        role: 'slider',
        tabindex: '0',
        'aria-label': t('Seek'),
        'aria-valuemin': '0',
        'aria-valuemax': '0',
        'aria-valuenow': '0',
        'aria-valuetext': '0:00',
      }, [
        el('div', { class: 'vcp-scrub-track' }, [this.scrubBuffer, this.scrubHover, this.scrubFill, this.markers]),
        this.scrubThumb,
        this.tip,
      ]);
    }

    /** Insert `node` into a button group respecting data-order. */
    insertOrdered(group, node) {
      const order = Number(node.getAttribute('data-order') || 50);
      const next = Array.prototype.find.call(group.children, (c) => Number(c.getAttribute('data-order') || 50) > order);
      group.insertBefore(node, next || null);
    }

    /**
     * Add a control-bar button. Returns null when the admin switched the
     * control off (VidCellar → Player → Controls).
     */
    addButton(opts) {
      if (opts.key && this.controls[opts.key] === false) return null;
      const btn = el('button', {
        type: 'button',
        class: 'vcp-btn vcp-btn--' + (opts.key || 'custom') + (opts.cls ? ' ' + opts.cls : ''),
        'aria-label': opts.label,
        'data-order': String(opts.order || 50),
        html: VCP.icon(opts.icon),
      });
      if (opts.attrs) Object.keys(opts.attrs).forEach((k) => btn.setAttribute(k, opts.attrs[k]));
      btn.addEventListener('click', (event) => {
        event.stopPropagation();
        opts.onClick(event, btn);
      });
      this.insertOrdered(opts.side === 'left' ? this.left : this.right, btn);
      return btn;
    }

    setIcon(btn, icon, label) {
      if (!btn) return;
      btn.innerHTML = VCP.icon(icon);
      if (label) btn.setAttribute('aria-label', label);
    }

    addMenuPage(page) {
      this.menuPages.push(page);
      this.menuPages.sort((a, b) => (a.order || 50) - (b.order || 50));
      this.emit('menus');
    }

    announce(text) {
      this.live.textContent = '';
      setTimeout(() => { this.live.textContent = text; }, 30);
    }

    // ------------------------------------------------------------------
    // Media events
    // ------------------------------------------------------------------

    bindMedia() {
      const v = this.video;
      let waitTimer = null;
      let lastWhole = -1;

      const loop = () => {
        if (this.video.paused || this.video.ended) { this.ticking = false; return; }
        this.tick();
        this.raf = w.requestAnimationFrame(loop);
      };
      const startLoop = () => {
        if (this.ticking) return;
        this.ticking = true;
        this.raf = w.requestAnimationFrame(loop);
      };

      this.tick = () => {
        const time = v.currentTime || 0;
        const dur = this.duration();
        if (this.scrubber && !this.dragging) this.renderScrub(time, dur);
        const whole = Math.floor(time);
        if (whole !== lastWhole && this.timeCur) {
          lastWhole = whole;
          this.timeCur.textContent = formatTime(time);
        }
        this.emit('tick', time);
      };

      v.addEventListener('play', () => {
        this.root.classList.remove('vcp-paused', 'vcp-ended');
        this.root.classList.add('vcp-playing');
        this.setIcon(this.playBtn, 'pause', t('Pause'));
        if (this.bigPlay) this.setIcon(this.bigPlay, 'play', t('Play'));
        this.errorBox.hidden = true;
        // One player at a time: pausing the others also keeps a single mini-player.
        VCP.instances.forEach((other) => { if (other !== this && !other.video.paused) other.pause(); });
        this.hideControlsSoon();
        startLoop();
        this.emit('play');
      });
      v.addEventListener('pause', () => {
        this.root.classList.add('vcp-paused');
        this.root.classList.remove('vcp-playing');
        this.setIcon(this.playBtn, 'play', t('Play'));
        this.showControls();
        this.tick();
        this.emit('pause');
      });
      v.addEventListener('ended', () => {
        this.root.classList.add('vcp-ended');
        if (this.bigPlay) this.setIcon(this.bigPlay, 'replay', t('Replay'));
        this.setIcon(this.playBtn, 'replay', t('Replay'));
        this.emit('ended');
      });
      v.addEventListener('seeked', () => { this.tick(); this.emit('seeked'); });
      v.addEventListener('timeupdate', () => {
        if (!this.ticking) this.tick();
        if (this.root.classList.contains('vcp-waiting') && !v.paused) {
          clearTimeout(waitTimer);
          this.root.classList.remove('vcp-waiting');
        }
      });
      const onDuration = () => {
        const dur = this.duration();
        if (this.timeDur) this.timeDur.textContent = formatTime(dur);
        if (this.scrubber) this.scrubber.setAttribute('aria-valuemax', String(Math.floor(dur)));
        this.emit('duration', dur);
      };
      v.addEventListener('loadedmetadata', () => {
        onDuration();
        // A new src (e.g. MP4 fallback) resets playbackRate.
        v.defaultPlaybackRate = this.state.speed;
        v.playbackRate = this.state.speed;
        this.emit('loadedmetadata');
      });
      v.addEventListener('durationchange', onDuration);
      v.addEventListener('progress', () => this.renderBuffer());
      v.addEventListener('waiting', () => {
        clearTimeout(waitTimer);
        waitTimer = setTimeout(() => this.root.classList.add('vcp-waiting'), 500);
      });
      ['playing', 'canplay', 'seeked', 'pause'].forEach((type) => v.addEventListener(type, () => {
        clearTimeout(waitTimer);
        this.root.classList.remove('vcp-waiting');
      }));
      v.addEventListener('ratechange', () => {
        this.state.speed = v.playbackRate;
        this.emit('speed', v.playbackRate);
      });
      v.addEventListener('error', () => {
        const err = v.error;
        this.errorBox.textContent = err && err.code === 4
          ? t('This video format is not supported by your browser.')
          : t('Unable to play this video. Please refresh the page and try again.');
        this.errorBox.hidden = false;
        this.root.classList.remove('vcp-waiting');
      });
      v.addEventListener('enterpictureinpicture', () => { this.root.classList.add('vcp-pip'); this.emit('pip', true); });
      v.addEventListener('leavepictureinpicture', () => { this.root.classList.remove('vcp-pip'); this.emit('pip', false); });
      v.addEventListener('webkitpresentationmodechanged', () => {
        const on = v.webkitPresentationMode === 'picture-in-picture';
        this.root.classList.toggle('vcp-pip', on);
        this.emit('pip', on);
      });

      const onFs = () => {
        const on = fsElement() === this.root;
        this.root.classList.toggle('vcp-fullscreen', on);
        this.setIcon(this.fsBtn, on ? 'fullscreenExit' : 'fullscreen', on ? t('Exit fullscreen') : t('Fullscreen'));
        this.emit('fullscreen', on);
      };
      d.addEventListener('fullscreenchange', onFs);
      d.addEventListener('webkitfullscreenchange', onFs);
      v.addEventListener('webkitbeginfullscreen', () => this.emit('nativefullscreen', true));
      v.addEventListener('webkitendfullscreen', () => this.emit('nativefullscreen', false));
    }

    duration() {
      const dur = this.video.duration;
      if (Number.isFinite(dur) && dur > 0) return dur;
      // Live-ish / unknown durations: fall back to the seekable end.
      try {
        if (this.video.seekable && this.video.seekable.length) return this.video.seekable.end(this.video.seekable.length - 1);
      } catch (e) {}
      return Number(this.conf.duration) || 0;
    }

    renderScrub(time, dur) {
      const pct = dur > 0 ? clamp(time / dur, 0, 1) * 100 : 0;
      this.scrubFill.style.width = pct + '%';
      this.scrubThumb.style.left = pct + '%';
      const now = Math.floor(time);
      if (now !== this._ariaNow) {
        this._ariaNow = now;
        this.scrubber.setAttribute('aria-valuenow', String(now));
        this.scrubber.setAttribute('aria-valuetext', t('%1$s of %2$s', formatTime(time), formatTime(dur)));
      }
    }

    renderBuffer() {
      if (!this.scrubBuffer) return;
      const v = this.video;
      const dur = this.duration();
      if (!dur || !v.buffered.length) return;
      let end = 0;
      try {
        // The range that contains the playhead, not just the last one.
        for (let i = 0; i < v.buffered.length; i++) {
          if (v.buffered.start(i) <= v.currentTime + 0.5) end = v.buffered.end(i);
        }
      } catch (e) { return; }
      this.scrubBuffer.style.width = clamp(end / dur, 0, 1) * 100 + '%';
    }

    // ------------------------------------------------------------------
    // UI events
    // ------------------------------------------------------------------

    bindUi() {
      const root = this.root;

      if (this.bigPlay) this.bigPlay.addEventListener('click', (e) => { e.stopPropagation(); this.toggle(); });

      // Click the picture = play/pause. On touch, the first tap only reveals
      // the controls (like native mobile players).
      let lastPointer = 'mouse';
      this.video.addEventListener('pointerdown', (e) => { lastPointer = e.pointerType || 'mouse'; });
      this.video.addEventListener('click', () => {
        if (this.disabled) return;
        if (lastPointer === 'touch' && !root.classList.contains('vcp-controls-visible')) {
          this.showControls();
          this.hideControlsSoon();
          return;
        }
        this.toggle();
        root.focus({ preventScroll: true });
      });
      this.video.addEventListener('dblclick', () => { if (!this.disabled && this.controls.fullscreen !== false) this.toggleFullscreen(); });

      root.addEventListener('pointermove', (e) => {
        if (e.pointerType === 'touch') return;
        this.showControls();
        this.hideControlsSoon();
      });
      root.addEventListener('pointerleave', () => this.hideControlsSoon(600));
      root.addEventListener('focusin', () => { this.showControls(); this.hideControlsSoon(4000); });
      root.addEventListener('contextmenu', (e) => e.preventDefault());

      if (this.scrubber) this.bindScrubber();
      if (this.theaterBtn && VCP.prefs.get('theater', false)) this.toggleTheater(true, true);
    }

    bindScrubber() {
      const sc = this.scrubber;
      const ratioAt = (clientX) => {
        const rect = sc.getBoundingClientRect();
        return rect.width > 0 ? clamp((clientX - rect.left) / rect.width, 0, 1) : 0;
      };
      const showTip = (ratio) => {
        const dur = this.duration();
        const time = ratio * dur;
        let title = '';
        this.tipHooks.forEach((fn) => { const r = fn(time); if (r) title = r; });
        this.tipTitle.textContent = title;
        this.tipTime.textContent = formatTime(time);
        this.scrubHover.style.width = ratio * 100 + '%';
        // Keep the tooltip inside the player.
        const rect = sc.getBoundingClientRect();
        const tipW = this.tip.offsetWidth || 60;
        const x = clamp(ratio * rect.width, tipW / 2, Math.max(tipW / 2, rect.width - tipW / 2));
        this.tip.style.left = x + 'px';
        sc.classList.add('vcp-scrub--hover');
      };

      sc.addEventListener('pointerdown', (e) => {
        if (this.disabled || e.button > 0) return;
        e.preventDefault();
        this.dragging = true;
        this.wasPlaying = !this.video.paused;
        sc.classList.add('vcp-scrub--drag');
        try { sc.setPointerCapture(e.pointerId); } catch (err) {}
        const r = ratioAt(e.clientX);
        this.renderScrub(r * this.duration(), this.duration());
        showTip(r);
        sc.focus({ preventScroll: true });
      });
      sc.addEventListener('pointermove', (e) => {
        const r = ratioAt(e.clientX);
        if (this.dragging) this.renderScrub(r * this.duration(), this.duration());
        if (e.pointerType !== 'touch' || this.dragging) showTip(r);
      });
      const end = (e) => {
        if (!this.dragging) return;
        this.dragging = false;
        sc.classList.remove('vcp-scrub--drag');
        if (e.type !== 'pointercancel') this.seek(ratioAt(e.clientX) * this.duration());
        if (e.pointerType === 'touch') sc.classList.remove('vcp-scrub--hover');
      };
      sc.addEventListener('pointerup', end);
      sc.addEventListener('pointercancel', end);
      sc.addEventListener('pointerleave', () => { if (!this.dragging) sc.classList.remove('vcp-scrub--hover'); });

      sc.addEventListener('keydown', (e) => {
        const dur = this.duration();
        const now = this.video.currentTime;
        let to = null;
        switch (e.key) {
          case 'ArrowLeft': case 'ArrowDown': to = now - 5; break;
          case 'ArrowRight': case 'ArrowUp': to = now + 5; break;
          case 'PageDown': to = now - dur * 0.1; break;
          case 'PageUp': to = now + dur * 0.1; break;
          case 'Home': to = 0; break;
          case 'End': to = dur; break;
          default: return;
        }
        e.preventDefault();
        e.stopPropagation();
        this.seek(to);
      });
    }

    bindKeyboard() {
      this.root.addEventListener('keydown', (e) => {
        if (this.disabled || e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
        const tag = (e.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'select' || tag === 'textarea') return;
        const isButton = tag === 'button' || e.target.getAttribute('role') === 'menuitemradio' || e.target.getAttribute('role') === 'menuitem';
        const key = e.key;
        const v = this.video;
        let handled = true;
        switch (key) {
          case ' ': case 'Spacebar':
            if (isButton) return; // let the focused button do its own thing
            this.toggle(); break;
          case 'k': case 'K': this.toggle(); break;
          case 'ArrowLeft': this.seek(v.currentTime - 5); break;
          case 'ArrowRight': this.seek(v.currentTime + 5); break;
          case 'j': case 'J': this.seek(v.currentTime - 10); break;
          case 'l': case 'L': this.seek(v.currentTime + 10); break;
          case 'ArrowUp': this.setVolume(this.state.volume + 0.05); this.setMuted(false); break;
          case 'ArrowDown': this.setVolume(this.state.volume - 0.05); break;
          case 'm': case 'M': this.setMuted(!this.state.muted); break;
          case 'f': case 'F': if (this.controls.fullscreen !== false) this.toggleFullscreen(); break;
          case 't': case 'T': if (this.theaterBtn) this.toggleTheater(); break;
          case 'i': case 'I': if (this.pipBtn) this.togglePip(); break;
          case 'c': case 'C': this.emit('togglecaptions'); break;
          case '>': this.stepSpeed(1); break;
          case '<': this.stepSpeed(-1); break;
          case 'Home': this.seek(0); break;
          case 'End': this.seek(this.duration()); break;
          default:
            if (/^[0-9]$/.test(key)) { this.seek(this.duration() * Number(key) / 10); } else { handled = false; }
        }
        if (handled) {
          e.preventDefault();
          this.showControls();
          this.hideControlsSoon();
        }
      });
    }

    // ------------------------------------------------------------------
    // Controls visibility
    // ------------------------------------------------------------------

    showControls() {
      clearTimeout(this.hideTimer);
      this.root.classList.add('vcp-controls-visible');
    }

    hideControlsSoon(delay) {
      clearTimeout(this.hideTimer);
      this.hideTimer = setTimeout(() => {
        if (this.video.paused || this.menuOpen || this.dragging) return;
        this.root.classList.remove('vcp-controls-visible');
      }, delay || 2500);
    }

    // ------------------------------------------------------------------
    // Playback API
    // ------------------------------------------------------------------

    async play() {
      if (this.disabled) return;
      for (const hook of this.beforePlay) {
        try { if (await hook()) return; } catch (e) {}
      }
      try {
        if (this.video.ended) this.video.currentTime = 0;
        await this.video.play();
      } catch (err) {
        // Chromium can reject the initial MSE/HLS play before hls.js has
        // surfaced a fatal codec or media error. Do not leave the viewer at
        // 0:00 with an opaque error: tear down HLS and immediately retry the
        // same position with the universally supported progressive MP4.
        const canUseMp4Fallback = this.sourceMode === 'hls.js'
          && typeof this.fallbackToMp4 === 'function'
          && !this._vcpMp4FallbackAttempted
          && err && err.name !== 'NotAllowedError' && err.name !== 'AbortError';
        if (canUseMp4Fallback) {
          this._vcpMp4FallbackAttempted = true;
          const resumeAt = this.video.currentTime || 0;
          this.fallbackToMp4(resumeAt)
            .then(() => this.play())
            .catch(() => {
              this.errorBox.textContent = t('Unable to start playback. Please refresh the page and try again.');
              this.errorBox.hidden = false;
            });
          return;
        }
        // Autoplay refused (user-activation window expired): show Play.
        this.root.classList.add('vcp-paused');
        this.showControls();
        if (err && err.name !== 'NotAllowedError' && err.name !== 'AbortError') {
          this.errorBox.textContent = t('Unable to start playback. Please refresh the page and try again.');
          this.errorBox.hidden = false;
        }
      }
    }

    pause() { this.video.pause(); }

    toggle() {
      if (this.disabled) return;
      if (this.video.paused || this.video.ended) this.play(); else this.pause();
    }

    seek(time) {
      const dur = this.duration();
      const to = clamp(Number(time) || 0, 0, dur > 0 ? Math.max(0, dur - 0.05) : Infinity);
      try { this.video.currentTime = to; } catch (e) {}
      if (this.scrubber) this.renderScrub(to, dur);
      if (this.timeCur) this.timeCur.textContent = formatTime(to);
      this.emit('seek', to);
    }

    setVolume(value) {
      this.state.volume = clamp(Number(value) || 0, 0, 1);
      this.applyVolume();
      this.renderVolume();
      VCP.prefs.set('volume', this.state.volume);
    }

    setMuted(muted) {
      this.state.muted = !!muted;
      if (!muted && this.state.volume === 0) this.state.volume = 0.5;
      this.applyVolume();
      this.renderVolume();
      VCP.prefs.set('muted', this.state.muted);
    }

    /**
     * Volume goes to the <video>, or to an external audio-language element
     * (60-audio.js) while one is active; the video is then muted so the
     * two soundtracks never overlap.
     */
    applyVolume() {
      const v = this.video;
      if (this.audioSink) {
        v.muted = true;
        this.audioSink.volume = this.state.volume;
        this.audioSink.muted = this.state.muted;
      } else {
        v.volume = this.state.volume;
        v.muted = this.state.muted;
      }
    }

    setAudioSink(sink) {
      this.audioSink = sink || null;
      this.applyVolume();
    }

    renderVolume() {
      if (!this.muteBtn) return;
      const vol = this.state.muted ? 0 : this.state.volume;
      const icon = vol === 0 ? 'volumeMute' : (vol < 0.5 ? 'volumeLow' : 'volumeHigh');
      this.setIcon(this.muteBtn, icon, this.state.muted ? t('Unmute') : t('Mute'));
      this.volumeRange.value = String(vol);
      this.volumeRange.style.setProperty('--vcp-fill', vol * 100 + '%');
      this.volumeRange.setAttribute('aria-valuetext', Math.round(vol * 100) + '%');
    }

    setSpeed(rate) {
      const r = Number(rate) || 1;
      this.state.speed = r;
      this.video.defaultPlaybackRate = r;
      this.video.playbackRate = r;
      VCP.prefs.set('speed', r);
      this.announce(t('Speed %s', r + '×'));
    }

    stepSpeed(direction) {
      const list = this.S.speeds;
      const i = list.indexOf(this.state.speed);
      const next = list[clamp((i === -1 ? list.indexOf(1) : i) + direction, 0, list.length - 1)];
      if (next) this.setSpeed(next);
    }

    pipSupported() {
      const v = d.createElement('video');
      return !!((d.pictureInPictureEnabled && v.requestPictureInPicture) || typeof v.webkitSetPresentationMode === 'function');
    }

    async togglePip() {
      const v = this.video;
      try {
        if (d.pictureInPictureElement === v) {
          await d.exitPictureInPicture();
        } else if (d.pictureInPictureEnabled && v.requestPictureInPicture) {
          await v.requestPictureInPicture();
        } else if (typeof v.webkitSetPresentationMode === 'function') {
          v.webkitSetPresentationMode(v.webkitPresentationMode === 'picture-in-picture' ? 'inline' : 'picture-in-picture');
        }
      } catch (err) {
        this.announce(t('Picture-in-picture is not available.'));
      }
    }

    async toggleFullscreen() {
      const root = this.root;
      try {
        if (fsElement() === root) {
          await (d.exitFullscreen ? d.exitFullscreen() : d.webkitExitFullscreen());
          return;
        }
        this.emit('beforefullscreen');
        if (root.requestFullscreen) await root.requestFullscreen({ navigationUI: 'hide' });
        else if (root.webkitRequestFullscreen) root.webkitRequestFullscreen();
        else if (this.video.webkitEnterFullscreen) this.video.webkitEnterFullscreen(); // iPhone
      } catch (e) {}
    }

    toggleTheater(force, silent) {
      if (!this.shell) return;
      const on = typeof force === 'boolean' ? force : !this.state.theater;
      this.state.theater = on;
      // 100vw includes the scrollbar; subtract it so theater never scrolls sideways.
      this.shell.style.setProperty('--vcp-sbw', Math.max(0, w.innerWidth - d.documentElement.clientWidth) + 'px');
      this.shell.classList.toggle('vcp-shell--theater', on);
      this.root.classList.toggle('vcp-theater', on);
      if (this.theaterBtn) {
        this.setIcon(this.theaterBtn, on ? 'theaterExit' : 'theater', on ? t('Default view') : t('Theater mode'));
        this.theaterBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      }
      if (!silent) VCP.prefs.set('theater', on);
      this.emit('theater', on);
      try { this.shell.dispatchEvent(new CustomEvent('vidcellar:theater', { bubbles: true, detail: { on, player: this } })); } catch (e) {}
    }

    destroy() {
      this.pause();
      if (this.hls) { try { this.hls.destroy(); } catch (e) {} }
      VCP.instances = VCP.instances.filter((p) => p !== this);
      this.emit('destroy');
    }
  }

  VCP.Player = Player;
})(window, document);

/* ---- 40-menu.js ---- */
/**
 * VidCellar Player — settings menu.
 *
 * A two-level popup (like most streaming players): the main page lists
 * Chapters / Subtitles / Audio / Speed / Quality with their current value,
 * each opening a radio list. Pages are contributed by other modules via
 * player.addMenuPage(); a page whose visible() is false is left out, and
 * the gear button hides itself when no page is visible.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el } = VCP.util;
  const t = VCP.t;

  VCP.use('menu', (p) => {
    const menu = el('div', { class: 'vcp-menu', role: 'dialog', 'aria-label': t('Settings'), hidden: true, id: VCP.util.uid('vcp-menu') });
    p.root.appendChild(menu);
    p.menuEl = menu;

    const gear = el('button', {
      type: 'button',
      class: 'vcp-btn vcp-btn--settings',
      'aria-label': t('Settings'),
      'aria-haspopup': 'true',
      'aria-expanded': 'false',
      'aria-controls': menu.id,
      'data-order': '30',
      html: VCP.icon('settings'),
    });
    p.insertOrdered(p.right, gear);

    let openedDirect = false; // opened straight into a sub-page (e.g. chapters label)

    const visiblePages = () => p.menuPages.filter((page) => { try { return page.visible(); } catch (e) { return false; } });

    const refreshGear = () => { gear.hidden = visiblePages().length === 0; };

    const items = () => Array.prototype.slice.call(menu.querySelectorAll('[role="menuitem"], [role="menuitemradio"], .vcp-menu-back'));

    const focusFirst = (selector) => {
      const target = (selector && menu.querySelector(selector)) || items()[0];
      if (target) target.focus({ preventScroll: true });
    };

    function renderMain() {
      openedDirect = false;
      menu.innerHTML = '';
      const list = el('div', { class: 'vcp-menu-list', role: 'menu', 'aria-label': t('Settings') });
      visiblePages().forEach((page) => {
        let value = '';
        try { value = page.valueLabel ? page.valueLabel() : ''; } catch (e) {}
        const item = el('button', { type: 'button', class: 'vcp-menu-item', role: 'menuitem', 'aria-haspopup': 'true', 'data-page': page.id }, [
          el('span', { class: 'vcp-menu-icon', html: VCP.icon(page.icon) }),
          el('span', { class: 'vcp-menu-label', text: page.label }),
          el('span', { class: 'vcp-menu-value', text: value }),
          el('span', { class: 'vcp-menu-chevron', html: VCP.icon('chevronRight') }),
        ]);
        item.addEventListener('click', (e) => { e.stopPropagation(); renderPage(page); focusFirst('[aria-checked="true"]'); });
        list.appendChild(item);
      });
      menu.appendChild(list);
    }

    function renderPage(page) {
      menu.innerHTML = '';
      const back = el('button', { type: 'button', class: 'vcp-menu-back', 'aria-label': t('Back to settings') }, [
        el('span', { class: 'vcp-menu-icon', html: VCP.icon('chevronLeft') }),
        el('span', { class: 'vcp-menu-title', text: page.label }),
      ]);
      back.addEventListener('click', (e) => {
        e.stopPropagation();
        if (openedDirect) { close(true); return; }
        renderMain();
        focusFirst('[data-page="' + page.id + '"]');
      });
      const list = el('div', { class: 'vcp-menu-list vcp-menu-list--options', role: 'menu', 'aria-label': page.label });
      (page.items() || []).forEach((opt) => {
        const item = el('button', {
          type: 'button',
          class: 'vcp-menu-option' + (opt.selected ? ' is-selected' : ''),
          role: 'menuitemradio',
          'aria-checked': opt.selected ? 'true' : 'false',
        }, [
          el('span', { class: 'vcp-menu-check', html: opt.selected ? VCP.icon('check') : '' }),
          el('span', { class: 'vcp-menu-label', text: opt.label }),
          opt.hint ? el('span', { class: 'vcp-menu-hint', text: opt.hint }) : null,
        ]);
        item.addEventListener('click', (e) => {
          e.stopPropagation();
          page.select(opt.value);
          if (page.keepOpen) { renderPage(page); focusFirst('[aria-checked="true"]'); return; }
          close(true);
        });
        list.appendChild(item);
      });
      menu.appendChild(back);
      menu.appendChild(list);
    }

    function open(pageId) {
      if (p.disabled) return;
      const page = pageId && visiblePages().find((pg) => pg.id === pageId);
      if (page) { renderPage(page); openedDirect = true; } else { renderMain(); }
      menu.hidden = false;
      gear.setAttribute('aria-expanded', 'true');
      p.menuOpen = true;
      p.root.classList.add('vcp-menu-open');
      p.showControls();
      focusFirst(page ? '[aria-checked="true"]' : null);
      p.emit('menuopen');
    }

    function close(returnFocus) {
      if (menu.hidden) return;
      menu.hidden = true;
      gear.setAttribute('aria-expanded', 'false');
      p.menuOpen = false;
      p.root.classList.remove('vcp-menu-open');
      if (returnFocus) gear.focus({ preventScroll: true });
      p.hideControlsSoon();
      p.emit('menuclose');
    }

    p.openMenu = open;
    p.closeMenu = close;

    gear.addEventListener('click', (e) => {
      e.stopPropagation();
      if (menu.hidden) open(); else close(false);
    });

    menu.addEventListener('keydown', (e) => {
      const list = items();
      const i = list.indexOf(d.activeElement);
      if (e.key === 'ArrowDown') { e.preventDefault(); (list[i + 1] || list[0]).focus(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); (list[i - 1] || list[list.length - 1]).focus(); }
      else if (e.key === 'Home') { e.preventDefault(); list[0] && list[0].focus(); }
      else if (e.key === 'End') { e.preventDefault(); list[list.length - 1] && list[list.length - 1].focus(); }
      else if (e.key === 'Escape') {
        e.preventDefault();
        e.stopPropagation();
        const back = menu.querySelector('.vcp-menu-back');
        if (back && !openedDirect) back.click(); else close(true);
      } else if (e.key === 'ArrowLeft') {
        const back = menu.querySelector('.vcp-menu-back');
        if (back) { e.preventDefault(); back.click(); }
      } else if (e.key === 'ArrowRight' && d.activeElement && d.activeElement.getAttribute('data-page')) {
        e.preventDefault();
        d.activeElement.click();
      }
      e.stopPropagation(); // keep player shortcuts out of the menu
    });

    d.addEventListener('pointerdown', (e) => {
      if (menu.hidden) return;
      if (menu.contains(e.target) || gear.contains(e.target)) return;
      // Clicks on buttons that open the menu themselves (chapter label) are fine.
      if (e.target.closest && e.target.closest('[data-vcp-opens-menu]')) return;
      close(false);
    });

    p.on('menus', refreshGear);
    ['qualities', 'audiotracks', 'chapters', 'subtitles'].forEach((ev) => p.on(ev, () => setTimeout(refreshGear, 0)));
    p.on('fullscreen', () => close(false));
    p.on('dock', () => close(false));
    refreshGear();

    // ---- Built-in pages: speed and quality ---------------------------
    if (p.controls.speed !== false) {
      p.addMenuPage({
        id: 'speed',
        order: 40,
        icon: 'speed',
        label: t('Playback speed'),
        visible: () => p.S.speeds.length > 1,
        valueLabel: () => (p.state.speed === 1 ? t('Normal') : p.state.speed + '×'),
        items: () => p.S.speeds.map((r) => ({ value: r, label: r === 1 ? t('Normal') : r + '×', selected: r === p.state.speed })),
        select: (r) => p.setSpeed(r),
      });
    }

    if (p.controls.quality !== false) {
      let levels = [];
      let current = { auto: true, index: -1, label: t('Auto') };
      p.on('qualities', (list) => { levels = list || []; p.emit('menus'); });
      p.on('qualitychange', (q) => { current = q; });
      p.addMenuPage({
        id: 'quality',
        order: 50,
        icon: 'quality',
        label: t('Quality'),
        visible: () => levels.length > 1 && !!p.hls,
        valueLabel: () => current.label || t('Auto'),
        items: () => [{ value: -1, label: t('Auto'), hint: current.auto && current.current ? current.current : '', selected: current.auto }]
          .concat(levels.map((l) => ({ value: l.index, label: l.label, hint: l.height >= 2160 ? '4K' : (l.height >= 720 ? 'HD' : ''), selected: !current.auto && current.index === l.index }))),
        select: (index) => {
          VCP.source.setQuality(p, Number(index));
          p.announce(t('Quality: %s', Number(index) < 0 ? t('Auto') : (levels.find((l) => l.index === Number(index)) || {}).label));
        },
      });
    }
  });
})(window, document);

/* ---- 50-chapters.js ---- */
/**
 * VidCellar Player — chapters.
 *
 * Sources (set per video under VidCellar → Captions & Chapters):
 *   conf.tracks.chapters     [{start, title}] parsed server-side from a
 *                             timestamp list or the video description
 *   conf.tracks.chaptersUrl  a WebVTT chapters file (one cue = one chapter)
 *
 * Renders: timeline markers (click = jump to the chapter start), the
 * chapter title in the hover tooltip, the current chapter next to the
 * time (click = chapter menu) and a "Chapters" settings page.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el, formatTime } = VCP.util;
  const t = VCP.t;

  /** Normalise to sorted [{start, end, title}] with ends filled in. */
  function normalise(list, duration) {
    const out = (list || [])
      .map((c) => ({ start: Math.max(0, Number(c.start) || 0), end: Number(c.end) || 0, title: String(c.title || c.text || '').split('\n')[0].trim() }))
      .filter((c) => c.title !== '')
      .sort((a, b) => a.start - b.start);
    for (let i = 0; i < out.length; i++) {
      const next = out[i + 1];
      if (next) out[i].end = next.start;
      else if (!out[i].end || out[i].end <= out[i].start) out[i].end = duration || Infinity;
    }
    return out;
  }

  function chapterAt(chapters, time) {
    let found = null;
    for (let i = 0; i < chapters.length; i++) {
      if (chapters[i].start <= time + 0.01) found = chapters[i]; else break;
    }
    return found;
  }

  VCP.chapters = { normalise, chapterAt };

  VCP.use('chapters', (p) => {
    const tracks = p.conf.tracks || {};
    if (!(tracks.chapters && tracks.chapters.length) && !tracks.chaptersUrl) return;

    let raw = tracks.chapters || [];
    let chapters = [];
    let current = null;
    const enabled = p.controls.chapters !== false;

    const label = enabled ? el('button', {
      type: 'button',
      class: 'vcp-chapter-label',
      'data-order': '40',
      'data-vcp-opens-menu': '1',
      'aria-label': t('Chapters'),
      hidden: true,
    }) : null;
    if (label) {
      p.insertOrdered(p.left, label);
      label.addEventListener('click', (e) => { e.stopPropagation(); p.openMenu && p.openMenu('chapters'); });
    }

    function renderMarkers() {
      if (!p.markers) return;
      p.markers.innerHTML = '';
      const dur = p.duration();
      if (!dur) return;
      chapters.forEach((c, i) => {
        if (i === 0 && c.start < 0.5) return; // no gap at the very start
        const marker = el('button', {
          type: 'button',
          class: 'vcp-marker',
          tabindex: '-1', // the slider + chapter menu cover keyboard users
          'aria-label': t('Chapter: %s', c.title),
          style: 'left:' + (c.start / dur) * 100 + '%',
        });
        marker.addEventListener('pointerdown', (e) => { e.stopPropagation(); });
        marker.addEventListener('click', (e) => {
          e.stopPropagation();
          p.seek(c.start);
          p.announce(t('Chapter: %s', c.title));
        });
        p.markers.appendChild(marker);
      });
      p.root.classList.add('vcp-has-chapters');
    }

    function update(time) {
      const c = chapterAt(chapters, time);
      if (c === current) return;
      current = c;
      if (label) {
        label.hidden = !c;
        label.textContent = c ? c.title : '';
        if (c) label.setAttribute('aria-label', t('Chapter: %s. Open chapter list', c.title));
      }
      p.emit('chapterchange', c);
    }

    function rebuild() {
      chapters = normalise(raw, p.duration());
      p.chapters = chapters;
      renderMarkers();
      current = undefined;
      update(p.video.currentTime || 0);
      p.emit('chapters', chapters);
    }

    p.tipHooks.push((time) => {
      const c = chapterAt(chapters, time);
      return c ? c.title : '';
    });

    p.on('duration', rebuild);
    p.on('tick', update);

    if (tracks.chaptersUrl) {
      VCP.vtt.load(tracks.chaptersUrl)
        .then((cues) => { raw = cues.map((c) => ({ start: c.start, end: c.end, title: c.text })); rebuild(); })
        .catch(() => {});
    }
    rebuild();

    if (enabled) {
      p.addMenuPage({
        id: 'chapters',
        order: 10,
        icon: 'chapters',
        label: t('Chapters'),
        visible: () => chapters.length > 0,
        valueLabel: () => (current ? current.title : ''),
        items: () => chapters.map((c, i) => ({ value: i, label: c.title, hint: formatTime(c.start), selected: c === current })),
        select: (i) => {
          const c = chapters[Number(i)];
          if (!c) return;
          p.seek(c.start);
          if (p.video.paused) p.play();
          p.announce(t('Chapter: %s', c.title));
        },
      });
    }
  });
})(window);

/* ---- 55-captions.js ---- */
/**
 * VidCellar Player — multi-language subtitles / captions.
 *
 * Cues are parsed by 10-vtt.js and drawn in our own overlay, so they look
 * the same everywhere, sit above the control bar and stay visible in
 * fullscreen and the mini-player. Matching <track> elements are also added
 * (disabled) and switched on only while iOS shows its native fullscreen
 * player, which cannot display custom overlays.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el } = VCP.util;
  const t = VCP.t;

  VCP.use('captions', (p) => {
    const tracks = ((p.conf.tracks || {}).subtitles || []).filter((tr) => tr && tr.src);
    const api = {
      tracks,
      index: -1,
      cues: [],
      load: (i) => (tracks[i] ? VCP.vtt.load(tracks[i].src) : Promise.resolve([])),
    };
    p.captions = api;
    if (!tracks.length) return;

    const overlay = el('div', { class: 'vcp-captions', 'aria-hidden': 'true' });
    p.layers.appendChild(overlay);

    // Native tracks for iOS fullscreen only.
    const nativeTracks = tracks.map((tr) => {
      const node = el('track', { kind: tr.kind === 'captions' ? 'captions' : 'subtitles', label: tr.label, srclang: tr.lang, src: tr.src });
      p.video.appendChild(node);
      return node;
    });
    const setNativeMode = (showing) => {
      for (let i = 0; i < p.video.textTracks.length; i++) {
        p.video.textTracks[i].mode = showing && i === api.index ? 'showing' : 'disabled';
      }
    };
    setNativeMode(false);
    p.on('nativefullscreen', (on) => setNativeMode(on));

    let lastKey = '';
    function render(time) {
      if (api.index < 0 || !api.cues.length) {
        if (lastKey !== '') { overlay.innerHTML = ''; lastKey = ''; }
        return;
      }
      const active = VCP.vtt.activeAt(api.cues, time);
      const key = active.map((c) => c.start + ':' + c.end).join('|');
      if (key === lastKey) return;
      lastKey = key;
      overlay.innerHTML = '';
      active.forEach((cue) => {
        const line = el('span', { class: 'vcp-cue' });
        cue.text.split('\n').forEach((part, i) => {
          if (i) line.appendChild(document.createElement('br'));
          line.appendChild(document.createTextNode(part));
        });
        overlay.appendChild(el('div', { class: 'vcp-cue-wrap' }, [line]));
      });
    }

    let btn = null;
    let requestId = 0;
    function select(index, silent) {
      index = Number(index);
      if (!tracks[index]) index = -1;
      api.index = index;
      api.cues = [];
      lastKey = 'x';
      render(0);
      if (index >= 0) api.last = index;
      if (btn) {
        btn.setAttribute('aria-pressed', index >= 0 ? 'true' : 'false');
        btn.classList.toggle('is-active', index >= 0);
      }
      p.root.classList.toggle('vcp-captions-on', index >= 0);
      if (!silent) {
        VCP.prefs.set('captionLang', index >= 0 ? tracks[index].lang : 'off');
        p.announce(index >= 0 ? t('Subtitles: %s', tracks[index].label) : t('Subtitles off'));
      }
      const req = ++requestId;
      const done = (cues) => {
        if (req !== requestId) return; // a newer choice won
        api.cues = cues;
        lastKey = 'x';
        render(p.video.currentTime || 0);
        p.emit('captionchange', { index, track: tracks[index] || null, cues });
      };
      if (index < 0) { done([]); return; }
      api.load(index).then(done).catch(() => {
        if (req === requestId) p.announce(t('Subtitles could not be loaded.'));
      });
    }
    api.select = select;

    // Initial language: the viewer's last choice, else the default track.
    const pref = VCP.prefs.get('captionLang', null);
    let initial = -1;
    if (pref && pref !== 'off') {
      initial = tracks.findIndex((tr) => tr.lang === pref);
      if (initial < 0) initial = tracks.findIndex((tr) => tr.lang.split('-')[0] === String(pref).split('-')[0]);
    }
    if (initial < 0 && pref !== 'off' && p.S.captionsAuto) initial = tracks.findIndex((tr) => tr.default);
    api.last = initial >= 0 ? initial : Math.max(0, tracks.findIndex((tr) => tr.default));

    const toggle = () => select(api.index >= 0 ? -1 : api.last);

    if (p.controls.captions !== false) {
      btn = p.addButton({
        key: 'captions',
        side: 'right',
        order: 20,
        icon: 'cc',
        label: t('Subtitles/closed captions'),
        attrs: { 'aria-pressed': 'false' },
        onClick: toggle,
      });
      p.on('togglecaptions', toggle);

      p.addMenuPage({
        id: 'subtitles',
        order: 20,
        icon: 'cc',
        label: t('Subtitles/CC'),
        visible: () => true,
        valueLabel: () => (api.index >= 0 ? tracks[api.index].label : t('Off')),
        items: () => [{ value: -1, label: t('Off'), selected: api.index < 0 }].concat(
          tracks.map((tr, i) => ({ value: i, label: tr.label, hint: tr.kind === 'captions' ? 'CC' : '', selected: api.index === i }))
        ),
        select: (i) => select(i),
      });
    }

    p.on('tick', render);
    p.on('seek', render);
    select(initial, true);
    p.emit('subtitles', tracks);
  });
})(window);

/* ---- 60-audio.js ---- */
/**
 * VidCellar Player — audio language selection.
 *
 * Three sources, in order of preference:
 *   1. HLS alternate audio (EXT-X-MEDIA TYPE=AUDIO) via hls.js audioTracks
 *   2. Native audioTracks (Safari playing an HLS stream with alternates)
 *   3. External files set per video (Media Library), played by a hidden
 *      <audio> element kept in sync with the video; the video's own track
 *      is muted while one is selected.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const t = VCP.t;

  const SOFT_DRIFT = 0.12; // seconds: nudge the audio rate
  const HARD_DRIFT = 0.8;  // seconds: re-seek the audio

  VCP.use('audio', (p) => {
    const external = ((p.conf.tracks || {}).audio || []).filter((a) => a && a.src);
    const originalLabel = (p.conf.tracks || {}).originalAudioLabel || t('Original');
    let hlsTracks = [];
    let hlsCurrent = 0;
    let extIndex = -1; // -1 = original soundtrack
    let sink = null;

    // ---- external, synced <audio> ------------------------------------
    function ensureSink() {
      if (sink) return sink;
      sink = d.createElement('audio');
      sink.preload = 'auto';
      sink.className = 'vcp-audio-sink';
      sink.setAttribute('aria-hidden', 'true');
      p.root.appendChild(sink);
      const v = p.video;
      let lastSeek = 0;
      // Keep the soundtrack in sync: hard-seek only for big jumps (seeks,
      // stalls), otherwise nudge the audio rate by ±5% so tiny drift is
      // corrected inaudibly without triggering re-buffering.
      const sync = (force) => {
        if (!sink || extIndex < 0) return;
        const diff = sink.currentTime - v.currentTime;
        const now = Date.now();
        if (force || (Math.abs(diff) > HARD_DRIFT && now - lastSeek > 2000)) {
          lastSeek = now;
          try { sink.currentTime = v.currentTime; } catch (e) {}
          sink.playbackRate = v.playbackRate;
        } else if (Math.abs(diff) > SOFT_DRIFT) {
          sink.playbackRate = v.playbackRate * (diff > 0 ? 0.95 : 1.05);
        } else if (sink.playbackRate !== v.playbackRate) {
          sink.playbackRate = v.playbackRate;
        }
      };
      v.addEventListener('play', () => { if (extIndex >= 0) { sync(true); sink.play().catch(() => {}); } });
      v.addEventListener('playing', () => { if (extIndex >= 0 && sink.paused) sink.play().catch(() => {}); });
      v.addEventListener('pause', () => { if (sink) sink.pause(); });
      v.addEventListener('seeked', () => sync(true));
      v.addEventListener('ratechange', () => { if (sink) sink.playbackRate = v.playbackRate; });
      v.addEventListener('timeupdate', () => sync(false));
      v.addEventListener('ended', () => { if (sink) sink.pause(); });
      sink.addEventListener('error', () => {
        if (extIndex < 0) return;
        const entry = external[extIndex];
        // Protected links expire (and every range request is re-checked).
        // Ask the site for a fresh link once; if access is gone, fall back
        // to the original soundtrack.
        if (entry.refresh && !(entry.retriedAt && Date.now() - entry.retriedAt < 60000)) {
          entry.retriedAt = Date.now();
          entry.expires = 0;
          load(extIndex, true);
          return;
        }
        p.announce(t('This audio language could not be loaded.'));
        selectExternal(-1, true);
      });
      return sink;
    }

    /**
     * Signed audio URLs (VidCellar_Audio_Stream) expire. Refresh one that is
     * about to, via the site's refresh endpoint, which re-checks access.
     */
    function freshUrl(entry) {
      const now = Date.now() / 1000;
      if (!entry.refresh || !entry.expires || entry.expires - now > 120) return Promise.resolve(entry.src);
      return fetch(entry.refresh, { credentials: 'same-origin', cache: 'no-store' })
        .then((r) => (r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status))))
        .then((j) => {
          if (!j || !j.url) throw new Error('No URL');
          entry.src = j.url;
          entry.expires = Number(j.expires) || 0;
          return entry.src;
        });
    }

    function load(index, resume) {
      const v = p.video;
      const a = ensureSink();
      freshUrl(external[index]).then((url) => {
        if (extIndex !== index) return; // the viewer chose something else meanwhile
        a.src = url;
        a.playbackRate = v.playbackRate;
        const start = () => {
          try { a.currentTime = v.currentTime; } catch (e) {}
          if (!v.paused) a.play().catch(() => {});
        };
        if (a.readyState >= 1) start(); else a.addEventListener('loadedmetadata', start, { once: true });
      }).catch(() => {
        if (extIndex !== index) return;
        p.announce(t('This audio language could not be loaded.'));
        selectExternal(-1, true);
      });
      return resume;
    }

    function selectExternal(index, silent) {
      index = Number(index);
      const v = p.video;
      if (index < 0 || !external[index]) {
        extIndex = -1;
        if (sink) { sink.pause(); sink.removeAttribute('src'); sink.load(); }
        p.setAudioSink(null);
      } else {
        extIndex = index;
        p.setAudioSink(ensureSink());
        load(index, false);
      }
      if (!silent) {
        VCP.prefs.set('audioLang', extIndex >= 0 ? external[extIndex].lang : '');
        p.announce(t('Audio: %s', extIndex >= 0 ? external[extIndex].label : originalLabel));
      }
      p.emit('audiochange', extIndex);
    }

    // ---- HLS / native ---------------------------------------------------
    p.on('audiotracks', (list) => {
      hlsTracks = list || [];
      if (hlsTracks.length && extIndex >= 0) selectExternal(-1, true); // stream has its own languages
      if (p.hls) hlsCurrent = p.hls.audioTrack;
      // Apply the viewer's preferred language when the stream offers it.
      const pref = VCP.prefs.get('audioLang', '');
      if (pref && p.hls) {
        const match = hlsTracks.find((tr) => tr.lang === pref);
        if (match && match.index !== p.hls.audioTrack) p.hls.audioTrack = match.index;
      }
      p.emit('menus');
    });
    p.on('audiotrackchange', (id) => { hlsCurrent = id; });

    const nativeTracks = () => {
      const list = p.video.audioTracks;
      if (!list || !list.length || list.length < 2 || p.hls) return [];
      const out = [];
      for (let i = 0; i < list.length; i++) out.push({ index: i, label: list[i].label || list[i].language || (t('Track') + ' ' + (i + 1)), lang: list[i].language, enabled: list[i].enabled });
      return out;
    };
    if (p.video.audioTracks && p.video.audioTracks.addEventListener) {
      p.video.audioTracks.addEventListener('addtrack', () => p.emit('menus'));
    }

    function mode() {
      if (hlsTracks.length > 1 && p.hls) return 'hls';
      if (nativeTracks().length > 1) return 'native';
      if (external.length) return 'external';
      return '';
    }

    function options() {
      switch (mode()) {
        case 'hls':
          return hlsTracks.map((tr) => ({ value: tr.index, label: tr.label, hint: tr.lang, selected: tr.index === hlsCurrent }));
        case 'native':
          return nativeTracks().map((tr) => ({ value: tr.index, label: tr.label, hint: tr.lang, selected: tr.enabled }));
        case 'external':
          return [{ value: -1, label: originalLabel, selected: extIndex < 0 }].concat(
            external.map((a, i) => ({ value: i, label: a.label, hint: a.lang, selected: extIndex === i }))
          );
        default:
          return [];
      }
    }

    function select(value) {
      const m = mode();
      const n = Number(value);
      if (m === 'hls' && p.hls) {
        p.hls.audioTrack = n;
        hlsCurrent = n;
        const tr = hlsTracks.find((x) => x.index === n);
        if (tr) { VCP.prefs.set('audioLang', tr.lang); p.announce(t('Audio: %s', tr.label)); }
      } else if (m === 'native') {
        const list = p.video.audioTracks;
        for (let i = 0; i < list.length; i++) list[i].enabled = i === n;
      } else if (m === 'external') {
        selectExternal(n);
      }
    }

    p.audio = { options, select, mode };

    if (p.controls.audio !== false) {
      p.addMenuPage({
        id: 'audio',
        order: 25,
        icon: 'audio',
        label: t('Audio'),
        visible: () => options().length > 1,
        valueLabel: () => { const s = options().find((o) => o.selected); return s ? s.label : ''; },
        items: options,
        select,
      });
    }

    // Restore the viewer's preferred external language once metadata exists.
    const pref = VCP.prefs.get('audioLang', '');
    if (pref && external.length) {
      const i = external.findIndex((a) => a.lang === pref);
      if (i >= 0) p.video.addEventListener('loadedmetadata', () => { if (mode() === 'external') selectExternal(i, true); }, { once: true });
    }
  });
})(window, document);

/* ---- 70-transcript.js ---- */
/**
 * VidCellar Player — searchable, synchronised transcript.
 *
 * Built from the video's subtitle files (WebVTT). Works before the player
 * is activated: opening the transcript only fetches the .vtt file, and
 * clicking a line starts the player at that moment. Once playing, the
 * line being spoken is highlighted and kept in view inside the panel
 * (the page itself never scrolls). Search is case- and accent-insensitive
 * and highlights every match with Enter / Shift+Enter navigation.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el, formatTime, fold, debounce } = VCP.util;
  const t = VCP.t;

  const reducedMotion = () => w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /** Fold `text` keeping a map from folded index → original index. */
  function foldWithMap(text) {
    let folded = '';
    const map = [];
    for (let i = 0; i < text.length; i++) {
      const piece = fold(text[i]);
      for (let k = 0; k < piece.length; k++) map.push(i);
      folded += piece;
    }
    map.push(text.length);
    return { folded, map };
  }

  class Transcript {
    constructor(shell, conf) {
      this.shell = shell;
      this.conf = conf;
      this.tracks = ((conf.tracks || {}).subtitles || []).filter((tr) => tr && tr.src);
      this.lang = -1;
      this.cues = [];
      this.lines = [];
      this.active = -1;
      this.matches = [];
      this.matchIndex = -1;
      this.query = '';
      this.follow = true;
      this.userScrollAt = 0;
      this.player = null;
      this.built = false;
      this.panel = shell.querySelector('.vcp-transcript') || el('aside', { class: 'vcp-transcript', hidden: true });
      if (!this.panel.parentNode) shell.appendChild(this.panel);
      this.panel.id = this.panel.id || VCP.util.uid('vcp-transcript');
      this.toggles = Array.prototype.slice.call(shell.querySelectorAll('.vcp-transcript-toggle'));
      this.toggles.forEach((btn) => {
        btn.setAttribute('aria-controls', this.panel.id);
        btn.setAttribute('aria-expanded', 'false');
        btn.addEventListener('click', () => this.toggle());
      });
      shell._vcpTranscript = this;
    }

    defaultTrack() {
      const i = this.tracks.findIndex((tr) => tr.default);
      return i >= 0 ? i : 0;
    }

    build() {
      if (this.built) return;
      this.built = true;
      const p = this.panel;
      p.setAttribute('aria-label', t('Transcript'));
      p.classList.add('vcp-transcript--ready');

      this.searchInput = el('input', { type: 'search', class: 'vcp-tr-search', placeholder: t('Search transcript'), 'aria-label': t('Search transcript'), autocomplete: 'off', spellcheck: 'false' });
      this.count = el('span', { class: 'vcp-tr-count', 'aria-live': 'polite' });
      this.prevBtn = el('button', { type: 'button', class: 'vcp-tr-nav', 'aria-label': t('Previous match'), html: VCP.icon('up'), disabled: true });
      this.nextBtn = el('button', { type: 'button', class: 'vcp-tr-nav', 'aria-label': t('Next match'), html: VCP.icon('down'), disabled: true });
      this.closeBtn = el('button', { type: 'button', class: 'vcp-tr-close', 'aria-label': t('Close transcript'), html: VCP.icon('close') });
      this.langSelect = null;
      if (this.tracks.length > 1) {
        this.langSelect = el('select', { class: 'vcp-tr-lang', 'aria-label': t('Transcript language') },
          this.tracks.map((tr, i) => el('option', { value: String(i), text: tr.label })));
        this.langSelect.addEventListener('change', () => this.load(Number(this.langSelect.value), true));
      }
      this.resync = el('button', { type: 'button', class: 'vcp-tr-resync', hidden: true, text: t('Sync to video') });
      this.list = el('ol', { class: 'vcp-tr-list', tabindex: '0', 'aria-label': t('Transcript lines') });
      this.status = el('p', { class: 'vcp-tr-status', role: 'status' });

      const header = el('div', { class: 'vcp-tr-header' }, [
        el('h2', { class: 'vcp-tr-title', text: t('Transcript') }),
        this.langSelect,
        this.closeBtn,
      ]);
      const search = el('div', { class: 'vcp-tr-searchbar', role: 'search' }, [
        el('span', { class: 'vcp-tr-search-icon', html: VCP.icon('search') }),
        this.searchInput, this.count, this.prevBtn, this.nextBtn,
      ]);
      p.innerHTML = '';
      [header, search, this.status, this.list, this.resync].forEach((n) => n && p.appendChild(n));

      const runSearch = debounce(() => this.search(this.searchInput.value), 150);
      this.searchInput.addEventListener('input', runSearch);
      this.searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') { e.preventDefault(); this.search(this.searchInput.value, true); this.step(e.shiftKey ? -1 : 1); }
        else if (e.key === 'Escape' && this.searchInput.value) { e.preventDefault(); this.searchInput.value = ''; this.search(''); }
      });
      this.prevBtn.addEventListener('click', () => this.step(-1));
      this.nextBtn.addEventListener('click', () => this.step(1));
      this.closeBtn.addEventListener('click', () => { this.close(); if (this.toggles[0]) this.toggles[0].focus(); });
      this.resync.addEventListener('click', () => { this.follow = true; this.userScrollAt = 0; this.resync.hidden = true; this.scrollToLine(this.active, true); });

      // Manual scrolling pauses "follow along" until the viewer re-syncs.
      const userScroll = () => {
        this.userScrollAt = Date.now();
        if (this.player && !this.player.video.paused) { this.follow = false; this.resync.hidden = false; }
      };
      this.list.addEventListener('wheel', userScroll, { passive: true });
      this.list.addEventListener('touchmove', userScroll, { passive: true });
      this.list.addEventListener('keydown', (e) => { if (['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End'].indexOf(e.key) !== -1) userScroll(); });

      this.list.addEventListener('click', (e) => {
        const line = e.target.closest && e.target.closest('.vcp-tr-line');
        if (!line) return;
        const cue = this.cues[Number(line.getAttribute('data-i'))];
        if (cue) this.seekTo(cue.start);
      });
    }

    open() {
      this.build();
      this.panel.hidden = false;
      this.shell.classList.add('vcp-shell--transcript-open');
      this.toggles.forEach((b) => { b.setAttribute('aria-expanded', 'true'); b.classList.add('is-active'); });
      if (this.player && this.player.transcriptBtn) this.player.transcriptBtn.setAttribute('aria-pressed', 'true');
      if (!this.cues.length) {
        const capIndex = this.player && this.player.captions && this.player.captions.index >= 0 ? this.player.captions.index : -1;
        this.load(capIndex >= 0 ? capIndex : this.defaultTrack());
      } else {
        this.scrollToLine(this.active, true);
      }
      this.syncHeight();
    }

    close() {
      this.panel.hidden = true;
      this.shell.classList.remove('vcp-shell--transcript-open');
      this.toggles.forEach((b) => { b.setAttribute('aria-expanded', 'false'); b.classList.remove('is-active'); });
      if (this.player && this.player.transcriptBtn) this.player.transcriptBtn.setAttribute('aria-pressed', 'false');
    }

    toggle() { if (this.panel.hidden) this.open(); else this.close(); }

    load(index, fromSelect) {
      if (!this.tracks[index] || index === this.lang) return;
      this.lang = index;
      if (this.langSelect && !fromSelect) this.langSelect.value = String(index);
      this.status.textContent = t('Loading transcript…');
      this.status.hidden = false;
      VCP.vtt.load(this.tracks[index].src).then((cues) => {
        if (this.lang !== index) return;
        this.cues = cues;
        this.render();
        this.status.hidden = true;
      }).catch(() => {
        if (this.lang !== index) return;
        this.status.textContent = t('The transcript could not be loaded.');
        this.lang = -1;
      });
    }

    render() {
      const frag = d.createDocumentFragment();
      this.lines = this.cues.map((cue, i) => {
        const text = el('span', { class: 'vcp-tr-text' });
        if (cue.voice) text.appendChild(el('strong', { class: 'vcp-tr-voice', text: cue.voice + ': ' }));
        text.appendChild(d.createTextNode(cue.text.replace(/\n/g, ' ')));
        const btn = el('button', { type: 'button', class: 'vcp-tr-line', 'data-i': String(i), tabindex: '-1' }, [
          el('span', { class: 'vcp-tr-time', text: formatTime(cue.start) }),
          text,
        ]);
        frag.appendChild(el('li', null, [btn]));
        return { btn, text, plain: (cue.voice ? cue.voice + ': ' : '') + cue.text.replace(/\n/g, ' ') };
      });
      this.list.innerHTML = '';
      this.list.appendChild(frag);
      this.active = -1;
      if (this.query) this.search(this.query, true);
      if (this.player) this.update(this.player.video.currentTime || 0);
      if (!this.cues.length) {
        this.status.textContent = t('This transcript is empty.');
        this.status.hidden = false;
      }
    }

    // ---- sync -------------------------------------------------------
    attach(player) {
      this.player = player;
      player.on('tick', (time) => this.update(time));
      player.on('seek', (time) => { this.follow = true; this.resync && (this.resync.hidden = true); this.update(time); });
      player.on('captionchange', (c) => {
        // The transcript follows the subtitle language the viewer picked.
        if (c && c.index >= 0 && this.built && c.index !== this.lang) this.load(c.index);
      });
      player.on('play', () => { this.follow = true; if (this.resync) this.resync.hidden = true; });
      if (w.ResizeObserver) {
        const stage = this.shell.querySelector('.vcp-stage');
        if (stage) new ResizeObserver(() => this.syncHeight()).observe(stage);
      }
    }

    syncHeight() {
      const stage = this.shell.querySelector('.vcp-stage');
      if (stage) this.shell.style.setProperty('--vcp-stage-h', stage.offsetHeight + 'px');
    }

    update(time) {
      if (!this.built || this.panel.hidden || !this.cues.length) return;
      const i = VCP.vtt.indexAt(this.cues, time);
      if (i === this.active) return;
      const prev = this.lines[this.active];
      if (prev) { prev.btn.classList.remove('is-active'); prev.btn.removeAttribute('aria-current'); }
      this.active = i;
      const line = this.lines[i];
      if (!line) return;
      line.btn.classList.add('is-active');
      line.btn.setAttribute('aria-current', 'true');
      if (this.follow && Date.now() - this.userScrollAt > 1500) this.scrollToLine(i);
    }

    scrollToLine(i, instant) {
      const line = this.lines[i];
      if (!line) return;
      const li = line.btn.parentNode;
      const target = li.offsetTop - this.list.clientHeight / 3;
      const behavior = instant || reducedMotion() ? 'auto' : 'smooth';
      if (this.list.scrollTo) this.list.scrollTo({ top: Math.max(0, target), behavior });
      else this.list.scrollTop = Math.max(0, target);
    }

    seekTo(time) {
      if (this.player) {
        this.player.seek(time);
        if (this.player.video.paused) this.player.play();
        this.follow = true;
        if (this.resync) this.resync.hidden = true;
        return;
      }
      // Not activated yet: start the player at this line.
      if (VCP.activate) VCP.activate(this.shell, { startAt: time });
    }

    // ---- search -----------------------------------------------------
    search(query, keepIndex) {
      const q = fold(String(query || '').trim());
      this.query = query;
      // Clear previous highlights.
      this.matches.forEach((i) => this.paint(i, null));
      this.matches = [];
      if (!keepIndex) this.matchIndex = -1;
      if (q.length >= 1) {
        this.lines.forEach((line, i) => {
          const fm = foldWithMap(line.plain);
          const ranges = [];
          let from = 0;
          let at;
          while ((at = fm.folded.indexOf(q, from)) !== -1) {
            ranges.push([fm.map[at], fm.map[at + q.length]]);
            from = at + q.length;
          }
          if (ranges.length) { this.matches.push(i); this.paint(i, ranges); }
        });
      }
      const n = this.matches.length;
      if (this.matchIndex >= n) this.matchIndex = n - 1;
      this.prevBtn.disabled = this.nextBtn.disabled = n === 0;
      this.count.textContent = q ? (n ? (this.matchIndex >= 0 ? t('%1$s of %2$s', this.matchIndex + 1, n) : t('%s matches', n)) : t('No matches')) : '';
      this.list.classList.toggle('vcp-tr-list--searching', !!q);
      if (n && !keepIndex) this.step(1, true);
    }

    /** Re-render one line with <mark>ed ranges (or plain when null). */
    paint(i, ranges) {
      const line = this.lines[i];
      if (!line) return;
      line.text.textContent = '';
      line.btn.classList.toggle('is-match', !!ranges);
      line.btn.classList.remove('is-match-current');
      if (!ranges) {
        const cue = this.cues[i];
        if (cue.voice) line.text.appendChild(el('strong', { class: 'vcp-tr-voice', text: cue.voice + ': ' }));
        line.text.appendChild(d.createTextNode(cue.text.replace(/\n/g, ' ')));
        return;
      }
      let pos = 0;
      ranges.forEach(([a, b]) => {
        if (a > pos) line.text.appendChild(d.createTextNode(line.plain.slice(pos, a)));
        line.text.appendChild(el('mark', { class: 'vcp-tr-mark', text: line.plain.slice(a, b) }));
        pos = b;
      });
      if (pos < line.plain.length) line.text.appendChild(d.createTextNode(line.plain.slice(pos)));
    }

    step(dir, quiet) {
      const n = this.matches.length;
      if (!n) return;
      const prev = this.lines[this.matches[this.matchIndex]];
      if (prev) prev.btn.classList.remove('is-match-current');
      this.matchIndex = this.matchIndex < 0 ? (dir > 0 ? 0 : n - 1) : (this.matchIndex + dir + n) % n;
      const i = this.matches[this.matchIndex];
      const line = this.lines[i];
      line.btn.classList.add('is-match-current');
      this.count.textContent = t('%1$s of %2$s', this.matchIndex + 1, n);
      // Searching takes over the scroll position until playback re-syncs.
      this.follow = false;
      this.userScrollAt = Date.now();
      if (this.resync && this.player && !this.player.video.paused) this.resync.hidden = false;
      this.scrollToLine(i, quiet);
    }
  }

  VCP.Transcript = Transcript;

  // Control-bar button that opens/closes the shell's transcript.
  VCP.use('transcript', (p) => {
    const tr = p.shell && p.shell._vcpTranscript;
    if (!tr) return;
    tr.attach(p);
    p.transcriptBtn = p.addButton({
      key: 'transcript',
      side: 'right',
      order: 10,
      icon: 'transcript',
      label: t('Transcript'),
      attrs: { 'aria-pressed': tr.panel.hidden ? 'false' : 'true', 'aria-controls': tr.panel.id },
      onClick: () => {
        if (p.root.classList.contains('vcp-fullscreen')) p.toggleFullscreen();
        tr.toggle();
      },
    });
  });
})(window, document);

/* ---- 80-sticky.js ---- */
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

/* ---- 85-branding.js ---- */
/**
 * VidCellar Player — logo / watermark overlay (VidCellar → Player).
 *
 * The player itself carries no third-party branding: native browser
 * controls are disabled, remote-playback/download chrome is suppressed
 * and every control is drawn by VidCellar. This module adds only the
 * site owner's own logo.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el } = VCP.util;

  VCP.use('branding', (p) => {
    const logo = p.S.logo;
    if (!logo || !logo.url) return;
    const img = el('img', { src: logo.url, alt: logo.alt || '', decoding: 'async', draggable: 'false' });
    const pos = ['top-left', 'top-right', 'bottom-left', 'bottom-right'].indexOf(logo.position) !== -1 ? logo.position : 'top-right';
    let node;
    if (logo.link && /^https?:\/\//i.test(logo.link)) {
      node = el('a', { class: 'vcp-logo vcp-logo--' + pos, href: logo.link, target: '_blank', rel: 'noopener', 'aria-label': logo.alt || logo.link }, [img]);
      node.addEventListener('click', (e) => e.stopPropagation());
    } else {
      node = el('div', { class: 'vcp-logo vcp-logo--' + pos, 'aria-hidden': logo.alt ? null : 'true' }, [img]);
    }
    p.layers.appendChild(node);
  });
})(window);

/* ---- 86-watermark.js ---- */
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

/* ---- 88-ads.js ---- */
/**
 * VidCellar Player — advertisement breaks (data supplied by VidCellar Pro).
 *
 * conf.ads        [{url, duration}] short (≤15 s) MP4 spots
 * conf.adInterval minutes of *movie* time between mid-roll breaks
 *
 * A pre-roll plays before the first start; mid-rolls follow real playback
 * time, so seeking or editing the URL cannot trigger or skip a break.
 * While an ad plays the movie is paused, hidden and the controls are locked.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el } = VCP.util;
  const t = VCP.t;

  VCP.use('ads', (p) => {
    const ads = (Array.isArray(p.conf.ads) ? p.conf.ads : []).filter((a) => a && a.url);
    if (!ads.length) return;
    const intervalMin = Math.max(0, Math.min(60, Number(p.conf.adInterval) || 0));
    const interval = intervalMin * 60;

    const adVideo = el('video', { class: 'vcp-ad-video', playsinline: true, preload: 'auto' });
    adVideo.playsInline = true;
    const countdown = el('div', { class: 'vcp-ad-countdown', 'aria-live': 'polite' });
    const box = el('div', { class: 'vcp-ad', hidden: true, 'aria-label': t('Advertisement') }, [
      adVideo,
      el('div', { class: 'vcp-ad-badge', text: t('Advertisement') }),
      countdown,
    ]);
    p.root.appendChild(box);

    let playing = false;
    let timer = null;
    let prerollDone = false;
    let nextAt = interval > 0 ? interval : Infinity;
    let resumeAt = 0;
    let last = null;

    const choose = () => {
      if (ads.length === 1) return ads[0];
      const pool = ads.filter((a) => a !== last);
      return pool[Math.floor(Math.random() * pool.length)] || ads[0];
    };

    function finish() {
      if (!playing) return;
      playing = false;
      clearInterval(timer);
      adVideo.pause();
      adVideo.removeAttribute('src');
      adVideo.load();
      box.hidden = true;
      countdown.textContent = '';
      p.disabled = false;
      p.root.classList.remove('vcp-ad-playing');
      if (interval > 0) nextAt = resumeAt + interval;
      try { p.video.currentTime = resumeAt; } catch (e) {}
      p.video.play().catch(() => { p.showControls(); });
    }

    async function start() {
      if (playing) return false;
      const ad = choose();
      if (!ad) return false;
      last = ad;
      playing = true;
      resumeAt = p.video.currentTime || 0;
      p.video.pause();
      p.disabled = true;
      p.closeMenu && p.closeMenu(false);
      p.root.classList.add('vcp-ad-playing');
      box.hidden = false;
      adVideo.muted = p.state.muted;
      adVideo.volume = p.state.volume;
      adVideo.src = ad.url;
      try {
        await adVideo.play();
      } catch (e) {
        // Muted autoplay is allowed almost everywhere; try that once.
        try { adVideo.muted = true; await adVideo.play(); } catch (err) { finish(); return false; }
      }
      const tick = () => {
        const left = Math.max(0, Math.ceil((adVideo.duration || Number(ad.duration) || 15) - adVideo.currentTime));
        countdown.textContent = t('Advertisement • %ss', left);
      };
      tick();
      timer = setInterval(tick, 250);
      return true;
    }

    adVideo.addEventListener('ended', finish);
    adVideo.addEventListener('error', finish);
    adVideo.addEventListener('loadedmetadata', () => { if (adVideo.duration > 15.01) finish(); });

    // Pre-roll before the first start (and after a replay from the end).
    p.beforePlay.push(async () => {
      if (playing) return true;
      const atStart = (p.video.currentTime || 0) < 0.5 || p.video.ended;
      if (!prerollDone && atStart) {
        prerollDone = true;
        return start();
      }
      return false;
    });
    p.on('ended', () => { prerollDone = false; nextAt = interval > 0 ? interval : Infinity; });

    p.on('tick', (time) => {
      if (!playing && interval > 0 && time >= nextAt && !p.video.paused && !p.video.ended) start();
    });

    p.ads = { start, finish, isPlaying: () => playing };
  });
})(window);

/* ---- 95-trailer-modal.js ---- */
/**
 * VidCellar Player — trailer pop-up (2.2).
 *
 *   <button data-vc-trailer-open="ID">  →  <dialog id="ID" class="vc-trailer-modal">
 *
 * Opening shows the dialog as a modal (focus trapped, page inert, Esc
 * closes) and starts the trailer in the same white-label player. Closing —
 * close button, Esc, or a click on the backdrop — pauses the trailer, leaves
 * fullscreen and returns focus to the button. Browsers without <dialog>
 * get an equivalent fixed overlay.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;

  function playerIn(modal) {
    return modal.querySelector('[data-vcp-shell]');
  }

  function close(modal) {
    const shell = playerIn(modal);
    const p = shell && shell._vcp;
    if (p) {
      try { p.pause(); } catch (e) {}
      const fs = d.fullscreenElement || d.webkitFullscreenElement;
      if (fs && modal.contains(fs)) {
        try { (d.exitFullscreen || d.webkitExitFullscreen).call(d); } catch (e) {}
      }
    }
    if (typeof modal.close === 'function' && modal.open) modal.close();
    else { modal.removeAttribute('open'); modal.classList.remove('vc-trailer-modal--fallback'); }
    d.documentElement.classList.remove('vc-modal-open');
    if (modal._vcOpener) { try { modal._vcOpener.focus({ preventScroll: true }); } catch (e) {} }
  }

  function open(btn) {
    const modal = d.getElementById(btn.getAttribute('data-vc-trailer-open'));
    if (!modal) return;
    modal._vcOpener = btn;
    if (typeof modal.showModal === 'function') {
      if (!modal.open) modal.showModal();
    } else {
      modal.setAttribute('open', '');
      modal.classList.add('vc-trailer-modal--fallback');
    }
    d.documentElement.classList.add('vc-modal-open');
    if (!modal._vcBound) bindModal(modal);

    const shell = playerIn(modal);
    if (shell) {
      if (!shell._vcpBound && VCP.init) VCP.init(modal);
      // Start (or resume) inside the click's user activation so autoplay
      // with sound is allowed.
      if (shell._vcp) { shell._vcp.play(); }
      else if (VCP.activate) { VCP.activate(shell); }
      const closeBtn = modal.querySelector('[data-vc-trailer-close]');
      setTimeout(() => { const target = (shell._vcp && shell._vcp.playBtn) || closeBtn; if (target) target.focus({ preventScroll: true }); }, 60);
    }
  }

  function bindModal(modal) {
    modal._vcBound = true;
    modal.addEventListener('click', (e) => {
      if (e.target.closest('[data-vc-trailer-close]')) { close(modal); return; }
      // Click on the backdrop (the dialog element itself, outside the panel).
      if (e.target === modal) close(modal);
    });
    modal.addEventListener('cancel', (e) => { e.preventDefault(); close(modal); });
    modal.addEventListener('close', () => {
      d.documentElement.classList.remove('vc-modal-open');
      const shell = playerIn(modal);
      if (shell && shell._vcp) { try { shell._vcp.pause(); } catch (e) {} }
    });
    modal.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && modal.classList.contains('vc-trailer-modal--fallback')) close(modal);
    });
  }

  d.addEventListener('click', (e) => {
    const btn = e.target.closest && e.target.closest('[data-vc-trailer-open]');
    if (!btn) return;
    e.preventDefault();
    open(btn);
  });

  VCP.trailer = { open, close };
})(window, document);

/* ---- 99-boot.js ---- */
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
