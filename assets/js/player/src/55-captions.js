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
