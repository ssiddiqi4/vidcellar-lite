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
