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
