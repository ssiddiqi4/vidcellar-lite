/**
 * VidCellar Player — logo / watermark overlay (VidCellar → Player).
 *
 * The player itself carries no third-party branding: native browser
 * controls are disabled, remote-playback/download chrome is suppressed
 * and every control is drawn by VidCellar. This module adds only the
 * site owner's own logo.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el } = VCP.util;

  VCP.use('branding', (p) => {
    const logo = p.S.logo;
    if (!logo || !logo.url) return;
    const img = el('img', { src: logo.url, alt: logo.alt || '', decoding: 'async', draggable: 'false' });
    const pos = ['top-left', 'top-right', 'bottom-left', 'bottom-right'].indexOf(logo.position) !== -1 ? logo.position : 'top-right';
    let node;
    if (logo.link && /^https?:\/\//i.test(logo.link)) {
      node = el('a', { class: 'vcp-logo vcp-logo--' + pos, href: logo.link, target: '_blank', rel: 'noopener', 'aria-label': logo.alt || logo.link }, [img]);
      node.addEventListener('click', (e) => e.stopPropagation());
    } else {
      node = el('div', { class: 'vcp-logo vcp-logo--' + pos, 'aria-hidden': logo.alt ? null : 'true' }, [img]);
    }
    p.layers.appendChild(node);
  });
})(window);
