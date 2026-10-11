/**
 * VidCellar Player — trailer pop-up (2.2).
 *
 *   <button data-vc-trailer-open="ID">  →  <dialog id="ID" class="vc-trailer-modal">
 *
 * Opening shows the dialog as a modal (focus trapped, page inert, Esc
 * closes) and starts the trailer in the same white-label player. Closing —
 * close button, Esc, or a click on the backdrop — pauses the trailer, leaves
 * fullscreen and returns focus to the button. Browsers without <dialog>
 * get an equivalent fixed overlay.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;

  function playerIn(modal) {
    return modal.querySelector('[data-vcp-shell]');
  }

  function close(modal) {
    const shell = playerIn(modal);
    const p = shell && shell._vcp;
    if (p) {
      try { p.pause(); } catch (e) {}
      const fs = d.fullscreenElement || d.webkitFullscreenElement;
      if (fs && modal.contains(fs)) {
        try { (d.exitFullscreen || d.webkitExitFullscreen).call(d); } catch (e) {}
      }
    }
    if (typeof modal.close === 'function' && modal.open) modal.close();
    else { modal.removeAttribute('open'); modal.classList.remove('vc-trailer-modal--fallback'); }
    d.documentElement.classList.remove('vc-modal-open');
    if (modal._vcOpener) { try { modal._vcOpener.focus({ preventScroll: true }); } catch (e) {} }
  }

  function open(btn) {
    const modal = d.getElementById(btn.getAttribute('data-vc-trailer-open'));
    if (!modal) return;
    modal._vcOpener = btn;
    if (typeof modal.showModal === 'function') {
      if (!modal.open) modal.showModal();
    } else {
      modal.setAttribute('open', '');
      modal.classList.add('vc-trailer-modal--fallback');
    }
    d.documentElement.classList.add('vc-modal-open');
    if (!modal._vcBound) bindModal(modal);

    const shell = playerIn(modal);
    if (shell) {
      if (!shell._vcpBound && VCP.init) VCP.init(modal);
      // Start (or resume) inside the click's user activation so autoplay
      // with sound is allowed.
      if (shell._vcp) { shell._vcp.play(); }
      else if (VCP.activate) { VCP.activate(shell); }
      const closeBtn = modal.querySelector('[data-vc-trailer-close]');
      setTimeout(() => { const target = (shell._vcp && shell._vcp.playBtn) || closeBtn; if (target) target.focus({ preventScroll: true }); }, 60);
    }
  }

  function bindModal(modal) {
    modal._vcBound = true;
    modal.addEventListener('click', (e) => {
      if (e.target.closest('[data-vc-trailer-close]')) { close(modal); return; }
      // Click on the backdrop (the dialog element itself, outside the panel).
      if (e.target === modal) close(modal);
    });
    modal.addEventListener('cancel', (e) => { e.preventDefault(); close(modal); });
    modal.addEventListener('close', () => {
      d.documentElement.classList.remove('vc-modal-open');
      const shell = playerIn(modal);
      if (shell && shell._vcp) { try { shell._vcp.pause(); } catch (e) {} }
    });
    modal.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && modal.classList.contains('vc-trailer-modal--fallback')) close(modal);
    });
  }

  d.addEventListener('click', (e) => {
    const btn = e.target.closest && e.target.closest('[data-vc-trailer-open]');
    if (!btn) return;
    e.preventDefault();
    open(btn);
  });

  VCP.trailer = { open, close };
})(window, document);
