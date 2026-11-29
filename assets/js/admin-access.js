/**
 * VidCellar admin — access-rule fields: show the role / membership choices
 * only when "Only selected roles / membership plans" is selected.
 * Copyright (C) 2026  Suhaib Siddiqi — GPLv2 or later.
 */
(function () {
	'use strict';
	function sync(box) {
		var checked = box.querySelector('input[type="radio"]:checked');
		var sub = box.querySelector('[data-vc-access-sub]');
		if (!sub) return;
		var mode = checked ? checked.value : '';
		sub.hidden = mode !== 'restricted' && mode !== 'logged_in';
		// The role / plan lists only matter for "restricted"; the paywall
		// message and upgrade link also apply to "logged-in users only".
		var who = sub.querySelector('[data-vc-access-who]');
		if (who) who.hidden = mode !== 'restricted';
	}
	function bind(root) {
		(root || document).querySelectorAll('[data-vc-access]').forEach(function (box) {
			if (box._vcBound) return;
			box._vcBound = true;
			box.addEventListener('change', function (e) { if (e.target && e.target.type === 'radio') sync(box); });
			sync(box);
		});
	}
	window.vidcellarBindAccess = bind;
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { bind(); });
	else bind();
})();
