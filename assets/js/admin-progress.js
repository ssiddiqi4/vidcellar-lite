/**
 * VidCellar admin — live encoding progress on VidCellar → Videos.
 *
 * Every status cell with data-active="1" is refreshed every few seconds from
 * admin-ajax (action vidcellar_progress). The server also advances the job
 * on each poll (throttled), so progress moves even when WP-Cron is idle.
 * Polling stops when nothing is running and pauses while the tab is hidden.
 *
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function () {
	'use strict';
	var cfg = window.vidcellarProgress || {};
	if (!cfg.ajaxUrl) return;

	var timer = null;
	var busy = false;
	var failures = 0;

	function activeIds() {
		var ids = [];
		document.querySelectorAll('[data-vc-status][data-active="1"]').forEach(function (cell) {
			ids.push(cell.getAttribute('data-vc-status'));
		});
		return ids;
	}

	function schedule(delay) {
		clearTimeout(timer);
		timer = setTimeout(poll, delay);
	}

	function poll() {
		if (busy) return;
		if (document.hidden) { schedule(cfg.interval || 4000); return; }
		var ids = activeIds();
		if (!ids.length) return;
		busy = true;
		var body = new URLSearchParams();
		body.append('action', 'vidcellar_progress');
		body.append('nonce', cfg.nonce);
		ids.forEach(function (id) { body.append('ids[]', id); });

		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				failures = 0;
				if (!res || !res.success || !res.data) return;
				Object.keys(res.data).forEach(function (id) {
					var row = res.data[id];
					var cell = document.querySelector('[data-vc-status="' + id + '"]');
					if (!cell) return;
					var tmp = document.createElement('div');
					tmp.innerHTML = row.html;
					var next = tmp.firstElementChild;
					if (!next) return;
					cell.replaceWith(next);
					// When a job just finished, reload once so the row's action
					// buttons (Rebuild HLS, Encrypt…) reflect the new state.
					if (!row.active && cell.getAttribute('data-active') === '1') {
						next.setAttribute('data-just-finished', '1');
						flagReload();
					}
				});
			})
			.catch(function () { failures++; })
			.then(function () {
				busy = false;
				syncAria();
				if (activeIds().length) schedule(Math.min(30000, (cfg.interval || 4000) * (1 + failures)));
			});
	}

	var reloadFlagged = false;
	function flagReload() {
		if (reloadFlagged) return;
		reloadFlagged = true;
		// Do not yank the page away while the admin is editing a row.
		setTimeout(function () {
			var editing = document.querySelector('.vc-edit-panel[style*="block"], .vc-edit-panel:not([style*="none"])');
			var typing = document.activeElement && /INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName);
			if (!editing && !typing) window.location.reload();
			else reloadFlagged = false;
		}, 1500);
	}

	function syncAria() {
		document.querySelectorAll('.vc-progress[role="progressbar"]').forEach(function (bar) {
			var v = bar.getAttribute('data-value');
			if (v === '' || v === null) {
				bar.removeAttribute('aria-valuenow');
				bar.setAttribute('aria-busy', 'true');
			} else {
				bar.setAttribute('aria-valuemin', '0');
				bar.setAttribute('aria-valuemax', '100');
				bar.setAttribute('aria-valuenow', v);
			}
		});
	}

	document.addEventListener('visibilitychange', function () { if (!document.hidden) schedule(200); });
	syncAria();
	if (activeIds().length) schedule(1500);
})();
