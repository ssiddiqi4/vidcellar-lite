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
