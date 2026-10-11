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
    player._vcpNative = !!VCP.source.supportsNativeHls();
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
