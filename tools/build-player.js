#!/usr/bin/env node
/**
 * Concatenate assets/js/player/src/*.js (in file-name order) into
 * assets/js/vidcellar-player.js. No dependencies, no transpiling:
 * the sources are already browser-ready ES2017.
 *
 *   node tools/build-player.js
 *
 * Copyright (C) 2026 Suhaib Siddiqi — GPLv2 or later.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const srcDir = path.join(root, 'assets/js/player/src');
const out = path.join(root, 'assets/js/vidcellar-player.js');

const files = fs.readdirSync(srcDir).filter((f) => f.endsWith('.js')).sort();
const banner = '/*! VidCellar Player 2.0 — built from assets/js/player/src by tools/build-player.js. GPLv2 or later. */\n';
const body = files.map((f) => '\n/* ---- ' + f + ' ---- */\n' + fs.readFileSync(path.join(srcDir, f), 'utf8').trim() + '\n').join('');
fs.writeFileSync(out, banner + body);
console.log('Wrote ' + path.relative(root, out) + ' (' + files.length + ' modules, ' + Buffer.byteLength(banner + body) + ' bytes)');

// Optional: `npm i -D terser` to also write the .min.js WordPress loads by default.
let terser = null;
try { terser = require('terser'); } catch (e) { console.log('terser not installed: skipped vidcellar-player.min.js (the plugin then loads the unminified file).'); }
if (terser) {
  terser.minify(banner + body, { compress: true, mangle: true, format: { comments: /^!/ } }).then((r) => {
    fs.writeFileSync(out.replace(/\.js$/, '.min.js'), r.code);
    console.log('Wrote assets/js/vidcellar-player.min.js (' + Buffer.byteLength(r.code) + ' bytes)');
  });
}
