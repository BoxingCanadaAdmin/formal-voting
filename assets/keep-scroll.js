/**
 * Keep your place on the page.
 *
 * Most buttons in the committee screens send a form, the server saves, and the browser comes back to the same
 * screen — which used to land at the very top. This remembers where you were (the section or table row you were
 * working in, and how far down it was) when you press a button, and puts you back there when the same screen comes
 * back. The confirmation message ("Member saved.") is shown in a small toast so you still see it.
 *
 * - Only when the same screen comes back (same page, view, committee/meeting/item); a different screen opens at the top.
 * - When the new address has an #anchor, only if it is the general #fv one or the section you were working in
 *   (otherwise the server chose where to land); never after 2 minutes.
 * - Also for filter forms (period, "last N meetings") and action links with a security token.
 */
(function () {
	'use strict';
	var KEY = 'fv_keep_scroll';
	var IDENT = ['page', 'view', 'id', 'tab', 'fv_manage', 'fv_meeting', 'fv_c', 'committee', 'meeting_id', 'page_id', 'p'];

	/** What identifies a screen: its path and the few address parameters that pick the screen (not notices or filters). */
	function ident(href) {
		try {
			var u = new URL(href, window.location.href);
			var o = { path: u.pathname };
			IDENT.forEach(function (k) { if (u.searchParams.has(k)) { o[k] = u.searchParams.get(k); } });
			return o;
		} catch (e) { return null; }
	}

	/** Same screen: same path, and no identifying parameter that both addresses have differs. */
	function same(a, b) {
		if (!a || !b || a.path !== b.path) { return false; }
		for (var i = 0; i < IDENT.length; i++) {
			var k = IDENT[i];
			if (k in a && k in b && a[k] !== b[k]) { return false; }
		}
		return true;
	}

	/** The closest element with an id (a row, a section, an item) — a steadier landmark than the raw scroll position. */
	function landmark(el) {
		while (el && el !== document.body) {
			if (el.id && !/^(wpbody|wpbody-content|wpcontent|wpwrap|bc-main)$/.test(el.id)) { return el; }
			el = el.parentElement;
		}
		return null;
	}

	function remember(el, targetHref) {
		try {
			var mark = landmark(el);
			var data = {
				here: ident(window.location.href),
				target: targetHref ? ident(targetHref) : null,
				y: window.scrollY || window.pageYOffset || 0,
				id: mark ? mark.id : '',
				top: mark ? mark.getBoundingClientRect().top : 0,
				t: Date.now()
			};
			sessionStorage.setItem(KEY, JSON.stringify(data));
		} catch (e) { /* storage unavailable: nothing to keep */ }
	}

	function inScope(el) {
		return !!(el.closest && el.closest('.fv-admin, .fv-front-admin, .fv-manage, .fv, .fv-wrap, .fv-committee, .fv-site-admin'));
	}

	document.addEventListener('submit', function (ev) {
		var f = ev.target;
		if (!f || !inScope(f) || ev.defaultPrevented) { return; }
		// For a form posted elsewhere (admin-post.php) the server sends us back; for GET forms the action is the target.
		var target = (f.method || 'get').toLowerCase() === 'get' ? f.action : '';
		remember(ev.submitter || f, target);
	}, false);

	document.addEventListener('click', function (ev) {
		var a = ev.target.closest ? ev.target.closest('a[href]') : null;
		if (!a || !inScope(a) || a.target === '_blank' || ev.defaultPrevented) { return; }
		var h = a.getAttribute('href') || '';
		if (/_wpnonce=|admin-post\.php|fv_caction=/.test(h)) { remember(a, ''); }
	}, false);

	function toast() {
		var n = document.querySelector('.fv-admin .notice, .fv-front-admin .notice, .fv-notice, .notice.fv-notice, #message.notice');
		if (!n) { return; }
		var r = n.getBoundingClientRect();
		if (r.bottom > 0 && r.top < window.innerHeight) { return; } // Already on screen.
		var text = (n.innerText || n.textContent || '').replace(/\s*Dismiss this notice\.?\s*$/i, '').trim();
		if (!text) { return; }
		var t = document.createElement('div');
		t.className = 'fv-toast' + (/error|notice-error|fv-error/.test(n.className) ? ' is-error' : '');
		t.setAttribute('role', 'status');
		t.textContent = text.length > 300 ? text.slice(0, 297) + '…' : text;
		t.addEventListener('click', function () { t.remove(); });
		document.body.appendChild(t);
		setTimeout(function () { t.classList.add('is-out'); setTimeout(function () { t.remove(); }, 400); }, 6000);
	}

	function restore() {
		var raw;
		try { raw = sessionStorage.getItem(KEY); sessionStorage.removeItem(KEY); } catch (e) { return; }
		if (!raw) { return; }
		var d;
		try { d = JSON.parse(raw); } catch (e) { return; }
		if (!d || Date.now() - d.t > 120000) { return; }
		var now = ident(window.location.href);
		if (!same(now, d.here) && !same(now, d.target)) { return; }
		var el = d.id ? document.getElementById(d.id) : null;
		// An #anchor in the address: the server pointed at a section. Keep the exact place only when it is the
		// general "#fv" anchor (top of the committee area) or the section that holds where you were.
		var hash = window.location.hash ? decodeURIComponent(window.location.hash.slice(1)) : '';
		if (hash && hash !== 'fv') {
			var sec = document.getElementById(hash);
			if (!sec) { return; }
			var secTop = sec.getBoundingClientRect().top + (window.scrollY || 0);
			var inside = el ? (sec === el || sec.contains(el) || el.contains(sec)) : d.y >= secTop - 150;
			if (!inside) { return; }
		}
		if ('scrollRestoration' in history) { history.scrollRestoration = 'manual'; }
		if (el) {
			window.scrollTo(0, Math.max(0, el.getBoundingClientRect().top + (window.scrollY || 0) - d.top));
		} else {
			window.scrollTo(0, d.y);
		}
		toast();
	}

	if (document.readyState === 'complete') {
		setTimeout(restore, 0);
	} else {
		window.addEventListener('load', function () { setTimeout(restore, 0); });
	}
})();
