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
