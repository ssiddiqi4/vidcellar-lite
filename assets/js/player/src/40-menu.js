/**
 * VidCellar Player — settings menu.
 *
 * A two-level popup (like most streaming players): the main page lists
 * Chapters / Subtitles / Audio / Speed / Quality with their current value,
 * each opening a radio list. Pages are contributed by other modules via
 * player.addMenuPage(); a page whose visible() is false is left out, and
 * the gear button hides itself when no page is visible.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function (w, d) {
  'use strict';
  const VCP = w.VidCellarPlayer;
  const { el } = VCP.util;
  const t = VCP.t;

  VCP.use('menu', (p) => {
    const menu = el('div', { class: 'vcp-menu', role: 'dialog', 'aria-label': t('Settings'), hidden: true, id: VCP.util.uid('vcp-menu') });
    p.root.appendChild(menu);
    p.menuEl = menu;

    const gear = el('button', {
      type: 'button',
      class: 'vcp-btn vcp-btn--settings',
      'aria-label': t('Settings'),
      'aria-haspopup': 'true',
      'aria-expanded': 'false',
      'aria-controls': menu.id,
      'data-order': '30',
      html: VCP.icon('settings'),
    });
    p.insertOrdered(p.right, gear);

    let openedDirect = false; // opened straight into a sub-page (e.g. chapters label)

    const visiblePages = () => p.menuPages.filter((page) => { try { return page.visible(); } catch (e) { return false; } });

    const refreshGear = () => { gear.hidden = visiblePages().length === 0; };

    const items = () => Array.prototype.slice.call(menu.querySelectorAll('[role="menuitem"], [role="menuitemradio"], .vcp-menu-back'));

    const focusFirst = (selector) => {
      const target = (selector && menu.querySelector(selector)) || items()[0];
      if (target) target.focus({ preventScroll: true });
    };

    function renderMain() {
      openedDirect = false;
      menu.innerHTML = '';
      const list = el('div', { class: 'vcp-menu-list', role: 'menu', 'aria-label': t('Settings') });
      visiblePages().forEach((page) => {
        let value = '';
        try { value = page.valueLabel ? page.valueLabel() : ''; } catch (e) {}
        const item = el('button', { type: 'button', class: 'vcp-menu-item', role: 'menuitem', 'aria-haspopup': 'true', 'data-page': page.id }, [
          el('span', { class: 'vcp-menu-icon', html: VCP.icon(page.icon) }),
          el('span', { class: 'vcp-menu-label', text: page.label }),
          el('span', { class: 'vcp-menu-value', text: value }),
          el('span', { class: 'vcp-menu-chevron', html: VCP.icon('chevronRight') }),
        ]);
        item.addEventListener('click', (e) => { e.stopPropagation(); renderPage(page); focusFirst('[aria-checked="true"]'); });
        list.appendChild(item);
      });
      menu.appendChild(list);
    }

    function renderPage(page) {
      menu.innerHTML = '';
      const back = el('button', { type: 'button', class: 'vcp-menu-back', 'aria-label': t('Back to settings') }, [
        el('span', { class: 'vcp-menu-icon', html: VCP.icon('chevronLeft') }),
        el('span', { class: 'vcp-menu-title', text: page.label }),
      ]);
      back.addEventListener('click', (e) => {
        e.stopPropagation();
        if (openedDirect) { close(true); return; }
        renderMain();
        focusFirst('[data-page="' + page.id + '"]');
      });
      const list = el('div', { class: 'vcp-menu-list vcp-menu-list--options', role: 'menu', 'aria-label': page.label });
      (page.items() || []).forEach((opt) => {
        const item = el('button', {
          type: 'button',
          class: 'vcp-menu-option' + (opt.selected ? ' is-selected' : ''),
          role: 'menuitemradio',
          'aria-checked': opt.selected ? 'true' : 'false',
        }, [
          el('span', { class: 'vcp-menu-check', html: opt.selected ? VCP.icon('check') : '' }),
          el('span', { class: 'vcp-menu-label', text: opt.label }),
          opt.hint ? el('span', { class: 'vcp-menu-hint', text: opt.hint }) : null,
        ]);
        item.addEventListener('click', (e) => {
          e.stopPropagation();
          page.select(opt.value);
          if (page.keepOpen) { renderPage(page); focusFirst('[aria-checked="true"]'); return; }
          close(true);
        });
        list.appendChild(item);
      });
      menu.appendChild(back);
      menu.appendChild(list);
    }

    function open(pageId) {
      if (p.disabled) return;
      const page = pageId && visiblePages().find((pg) => pg.id === pageId);
      if (page) { renderPage(page); openedDirect = true; } else { renderMain(); }
      menu.hidden = false;
      gear.setAttribute('aria-expanded', 'true');
      p.menuOpen = true;
      p.root.classList.add('vcp-menu-open');
      p.showControls();
      focusFirst(page ? '[aria-checked="true"]' : null);
      p.emit('menuopen');
    }

    function close(returnFocus) {
      if (menu.hidden) return;
      menu.hidden = true;
      gear.setAttribute('aria-expanded', 'false');
      p.menuOpen = false;
      p.root.classList.remove('vcp-menu-open');
      if (returnFocus) gear.focus({ preventScroll: true });
      p.hideControlsSoon();
      p.emit('menuclose');
    }

    p.openMenu = open;
    p.closeMenu = close;

    gear.addEventListener('click', (e) => {
      e.stopPropagation();
      if (menu.hidden) open(); else close(false);
    });

    menu.addEventListener('keydown', (e) => {
      const list = items();
      const i = list.indexOf(d.activeElement);
      if (e.key === 'ArrowDown') { e.preventDefault(); (list[i + 1] || list[0]).focus(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); (list[i - 1] || list[list.length - 1]).focus(); }
      else if (e.key === 'Home') { e.preventDefault(); list[0] && list[0].focus(); }
      else if (e.key === 'End') { e.preventDefault(); list[list.length - 1] && list[list.length - 1].focus(); }
      else if (e.key === 'Escape') {
        e.preventDefault();
        e.stopPropagation();
        const back = menu.querySelector('.vcp-menu-back');
        if (back && !openedDirect) back.click(); else close(true);
      } else if (e.key === 'ArrowLeft') {
        const back = menu.querySelector('.vcp-menu-back');
        if (back) { e.preventDefault(); back.click(); }
      } else if (e.key === 'ArrowRight' && d.activeElement && d.activeElement.getAttribute('data-page')) {
        e.preventDefault();
        d.activeElement.click();
      }
      e.stopPropagation(); // keep player shortcuts out of the menu
    });

    d.addEventListener('pointerdown', (e) => {
      if (menu.hidden) return;
      if (menu.contains(e.target) || gear.contains(e.target)) return;
      // Clicks on buttons that open the menu themselves (chapter label) are fine.
      if (e.target.closest && e.target.closest('[data-vcp-opens-menu]')) return;
      close(false);
    });

    p.on('menus', refreshGear);
    ['qualities', 'audiotracks', 'chapters', 'subtitles'].forEach((ev) => p.on(ev, () => setTimeout(refreshGear, 0)));
    p.on('fullscreen', () => close(false));
    p.on('dock', () => close(false));
    refreshGear();

    // ---- Built-in pages: speed and quality ---------------------------
    if (p.controls.speed !== false) {
      p.addMenuPage({
        id: 'speed',
        order: 40,
        icon: 'speed',
        label: t('Playback speed'),
        visible: () => p.S.speeds.length > 1,
        valueLabel: () => (p.state.speed === 1 ? t('Normal') : p.state.speed + '×'),
        items: () => p.S.speeds.map((r) => ({ value: r, label: r === 1 ? t('Normal') : r + '×', selected: r === p.state.speed })),
        select: (r) => p.setSpeed(r),
      });
    }

    if (p.controls.quality !== false) {
      let levels = [];
      let current = { auto: true, index: -1, label: t('Auto') };
      p.on('qualities', (list) => { levels = list || []; p.emit('menus'); });
      p.on('qualitychange', (q) => { current = q; });
      p.addMenuPage({
        id: 'quality',
        order: 50,
        icon: 'quality',
        label: t('Quality'),
        visible: () => levels.length > 1 && !!p.hls,
        valueLabel: () => current.label || t('Auto'),
        items: () => [{ value: -1, label: t('Auto'), hint: current.auto && current.current ? current.current : '', selected: current.auto }]
          .concat(levels.map((l) => ({ value: l.index, label: l.label, hint: l.height >= 2160 ? '4K' : (l.height >= 720 ? 'HD' : ''), selected: !current.auto && current.index === l.index }))),
        select: (index) => {
          VCP.source.setQuality(p, Number(index));
          p.announce(t('Quality: %s', Number(index) < 0 ? t('Auto') : (levels.find((l) => l.index === Number(index)) || {}).label));
        },
      });
    }
  });
})(window, document);
