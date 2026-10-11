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
