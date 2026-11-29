/* VidCellar viewer features: resume playback, next episode, watchlist, email opt-in, guest "continue watching". GPLv2 or later. */
(function () {
  'use strict';
  if (typeof vcViewer === 'undefined') return;
  var t = vcViewer.i18n || {};

  function post(path, body) {
    return fetch(vcViewer.restUrl + path, {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: { 'X-WP-Nonce': vcViewer.nonce, 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams(body || {})
    }).then(function (r) { return r.json(); });
  }
  function store(key, val) {
    try { if (val === undefined) return JSON.parse(localStorage.getItem(key) || 'null'); if (val === null) localStorage.removeItem(key); else localStorage.setItem(key, JSON.stringify(val)); } catch (e) { return null; }
  }
  function fmt(s) {
    s = Math.max(0, Math.floor(s)); var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), x = s % 60;
    return (h ? h + ':' + (m < 10 ? '0' : '') : '') + m + ':' + (x < 10 ? '0' : '') + x;
  }
  function mainVideo(el) {
    if (!el || el.tagName !== 'VIDEO' || el.closest('[data-vc-trailer], .vc-trailer')) return null;
    var box = el.closest('[data-video-id]');
    return box ? { box: box, id: parseInt(box.getAttribute('data-video-id'), 10) } : null;
  }
  function saved(id) {
    var local = store('vcp_' + id) || null;
    var server = vcViewer.progress && vcViewer.progress[id];
    var best = local;
    if (server && !server.done && (!best || (server.t > best.t))) best = { t: server.t, d: server.d };
    return best;
  }

  var lastSent = {}, lastSave = {};
  function save(v, info, force) {
    var now = Date.now(), d = v.duration || 0, p = v.currentTime || 0;
    if (!d || !isFinite(d)) return;
    if (!force && now - (lastSave[info.id] || 0) < 5000) return;
    lastSave[info.id] = now;
    if (p >= d - 20) store('vcp_' + info.id, null); else store('vcp_' + info.id, { t: p, d: d, ts: now });
    if (vcViewer.loggedIn && (force || now - (lastSent[info.id] || 0) > 20000) && Math.abs(p - (lastSent['p' + info.id] || -99)) > 5) {
      lastSent[info.id] = now; lastSent['p' + info.id] = p;
      post('/progress', { video_id: info.id, t: p, d: d });
    }
  }

  // Resume where the viewer stopped.
  document.addEventListener('loadedmetadata', function (e) {
    var info = mainVideo(e.target); if (!info || e.target.__vcResumed) return;
    e.target.__vcResumed = true;
    var s = saved(info.id), v = e.target;
    if (!s || s.t < 10 || !v.duration || s.t > v.duration - 20) return;
    v.currentTime = s.t;
    var bar = document.createElement('div');
    bar.className = 'vc-resume-note'; bar.setAttribute('role', 'status');
    bar.innerHTML = '<span></span> <button type="button"></button>';
    bar.firstChild.textContent = (t.resumed || 'Resumed from') + ' ' + fmt(s.t);
    bar.lastChild.textContent = t.startOver || 'Start over';
    bar.lastChild.addEventListener('click', function () { v.currentTime = 0; bar.remove(); });
    (v.parentNode || info.box).appendChild(bar);
    setTimeout(function () { bar.remove(); }, 8000);
  }, true);

  document.addEventListener('timeupdate', function (e) { var i = mainVideo(e.target); if (i) save(e.target, i, false); }, true);
  document.addEventListener('pause', function (e) { var i = mainVideo(e.target); if (i) save(e.target, i, true); }, true);
  window.addEventListener('pagehide', function () {
    document.querySelectorAll('video').forEach(function (v) { var i = mainVideo(v); if (i && v.currentTime > 0) save(v, i, true); });
  });

  // Next episode.
  document.addEventListener('ended', function (e) {
    var info = mainVideo(e.target); if (!info) return;
    store('vcp_' + info.id, null);
    var next = document.querySelector('.vc-next-up'); if (!next) return;
    var wrap = document.createElement('div'); wrap.className = 'vc-next-overlay'; wrap.setAttribute('role', 'alertdialog');
    var left = 8, msg = document.createElement('p'), go = document.createElement('button'), no = document.createElement('button');
    go.type = no.type = 'button'; go.textContent = t.playNow || 'Play now'; no.textContent = t.cancel || 'Cancel';
    wrap.appendChild(msg); wrap.appendChild(go); wrap.appendChild(no);
    (e.target.parentNode || info.box).appendChild(wrap);
    function tick() { msg.textContent = (t.nextIn || 'Next episode in') + ' ' + left + ' — ' + (next.getAttribute('data-vc-next-title') || ''); }
    tick();
    var timer = setInterval(function () { left--; if (left <= 0) { clearInterval(timer); window.location = next.href; } else tick(); }, 1000);
    go.addEventListener('click', function () { window.location = next.href; });
    no.addEventListener('click', function () { clearInterval(timer); wrap.remove(); });
  }, true);

  // Watchlist and email switch.
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-vc-watch]'); if (!b) return;
    e.preventDefault();
    if (!vcViewer.loggedIn) { window.alert(t.login || 'Please sign in.'); return; }
    post('/watchlist', { video_id: b.getAttribute('data-vc-watch') }).then(function (r) {
      if (b.hasAttribute('data-vc-remove-card')) { var item = b.closest('.vc-watch-item'); if (item) item.remove(); return; }
      b.classList.toggle('is-on', !!r.on); b.setAttribute('aria-pressed', r.on ? 'true' : 'false');
      b.textContent = r.on ? t.remove : t.add;
    });
  });
  document.addEventListener('change', function (e) {
    var c = e.target.closest('[data-vc-notify]'); if (!c) return;
    post('/notify', { on: c.checked ? 1 : 0 });
  });

  // Guests: "Continue watching" from this browser's memory.
  document.querySelectorAll('[data-vc-continue]').forEach(function (box) {
    var items = [];
    try {
      for (var i = 0; i < localStorage.length; i++) {
        var k = localStorage.key(i);
        if (k && k.indexOf('vcp_') === 0) { var v = JSON.parse(localStorage.getItem(k)); if (v && v.t > 10) items.push({ id: k.slice(4), ts: v.ts || 0 }); }
      }
    } catch (err) { return; }
    items.sort(function (a, b) { return b.ts - a.ts; });
    items = items.slice(0, parseInt(box.getAttribute('data-vc-continue'), 10) || 6);
    if (!items.length) return;
    fetch(vcViewer.restUrl + '/cards?ids=' + items.map(function (x) { return x.id; }).join(',')).then(function (r) { return r.json(); }).then(function (cards) {
      if (!cards.length) return;
      var grid = box.querySelector('.vc-grid'); grid.innerHTML = '';
      cards.forEach(function (c) { var d = document.createElement('div'); d.innerHTML = c.html; grid.appendChild(d.firstChild); });
      box.hidden = false;
    });
  });
})();
