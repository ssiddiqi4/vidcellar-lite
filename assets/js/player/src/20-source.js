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

  function needsHlsJs(conf) {
    return !!(conf && conf.hls) && !supportsNativeHls() && supportsMse() && !!VCP.config.hlsLib;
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

    const useMp4 = (resumeAt) => {
      player.sourceMode = 'mp4';
      player.emit('sourcemode', 'mp4');
      player.emit('qualities', []);
      player.emit('audiotracks', []);
      if (!mp4Url) return Promise.reject(new Error('No playable source.'));
      video.src = mp4Url;
      seekWhenReady(video, resumeAt);
      return Promise.resolve('mp4');
    };

    if (!hlsUrl) return useMp4(0);

    if (supportsNativeHls()) {
      player.sourceMode = 'native-hls';
      let lastNativeRefresh = 0;
      const onNativeError = (event) => {
        if (player.sourceMode !== 'native-hls' || player._vcpLocked) return;
        // Capture listener: at the target, capture listeners run before the
        // UI's (bubble) error handler, so the viewer never sees an error box.
        event.stopImmediatePropagation();
        const t = video.currentTime || 0;
        const wasPlaying = !video.paused;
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
      video.src = hlsUrl;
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
        startLevel: -1,
        maxBufferLength: 30,
        maxMaxBufferLength: 60,
        backBufferLength: 30,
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

      const giveUp = () => {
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

      const watchdog = setTimeout(() => { if (!settled) giveUp(); }, 15000);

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

      hls.on(Hls.Events.FRAG_LOADED, () => { networkRetries = 0; });

      hls.on(Hls.Events.ERROR, (event, data) => {
        if (!data.fatal) return;
        if (!settled || data.details === Hls.ErrorDetails.MANIFEST_INCOMPATIBLE_CODECS_ERROR) {
          clearTimeout(watchdog);
          giveUp();
          return;
        }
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
                if (!player._vcpLocked) reload(VCP.secure.rewrite(player, player.conf.hls || hlsUrl));
              });
            } else {
              reload(hlsUrl);
            }
            return;
          }
          if (networkRetries < 3) {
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

      hls.loadSource(hlsUrl);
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

  VCP.source = { attach, setQuality, needsHlsJs, prefetchHlsJs, loadHlsJs, supportsNativeHls };
})(window, document);
