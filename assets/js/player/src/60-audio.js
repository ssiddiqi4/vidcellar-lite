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
