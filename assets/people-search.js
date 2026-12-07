/**
 * People search: type part of a name or email, pick a person from the list, and the form's name, email and
 * branch/province fields are filled in. Works with the keyboard (arrows, Enter, Escape).
 * (No "&&" in this file's inline use: the website's text filter would mangle it — this is an external file.)
 */
(function () {
	'use strict';
	if (!window.fvPeople) { return; }
	var cfg = window.fvPeople;
	var SRC = { committee: 'committee', account: 'account', membership: 'member' };

	function setup(input) {
		if (input.dataset.fvReady) { return; }
		input.dataset.fvReady = '1';
		var box = input.parentNode.querySelector('.fv-people-list');
		var form = input.form;
		var timer = null, items = [], active = -1, last = '';

		function close() { box.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; }
		function fill(p) {
			if (!form) { return; }
			var set = function (name, val) { var f = form.querySelector('[name="' + name + '"]'); if (f) { f.value = val || ''; f.dispatchEvent(new Event('change', { bubbles: true })); } };
			set('name', p.name);
			set('email', p.email);
			if (p.province) { set('province', p.province); }
			input.value = p.name || p.email;
			close();
			var next = form.querySelector('[name="role"]') || form.querySelector('[name="email"]');
			if (next) { next.focus(); }
		}
		function render() {
			box.innerHTML = '';
			if (!items.length) {
				var e = document.createElement('div');
				e.className = 'fv-people-none';
				e.textContent = cfg.none;
				box.appendChild(e);
			}
			items.forEach(function (p, i) {
				var o = document.createElement('div');
				o.className = 'fv-people-opt' + (i === active ? ' is-active' : '');
				o.setAttribute('role', 'option');
				var n = document.createElement('strong'); n.textContent = p.name || p.email; o.appendChild(n);
				var m = document.createElement('span');
				m.textContent = [p.name ? p.email : '', p.province, SRC[p.source] || ''].filter(Boolean).join(' · ');
				o.appendChild(m);
				o.addEventListener('mousedown', function (ev) { ev.preventDefault(); fill(p); });
				box.appendChild(o);
			});
			box.hidden = false;
			input.setAttribute('aria-expanded', 'true');
		}
		function search() {
			var q = input.value.trim();
			if (q.length < 2) { close(); return; }
			if (q === last) { render(); return; }
			last = q;
			fetch(cfg.ajax + '?action=fv_people_search&nonce=' + encodeURIComponent(cfg.nonce) + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
				.then(function (r) { return r.json(); })
				.then(function (j) {
					if (input.value.trim() !== q) { return; }
					items = j.success ? j.data : [];
					active = items.length ? 0 : -1;
					render();
				})
				.catch(close);
		}
		input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(search, 180); });
		input.addEventListener('focus', function () { if (input.value.trim().length >= 2) { search(); } });
		input.addEventListener('blur', function () { setTimeout(close, 150); });
		input.addEventListener('keydown', function (e) {
			if (box.hidden) { return; }
			if (e.key === 'ArrowDown') { active = Math.min(items.length - 1, active + 1); render(); e.preventDefault(); }
			else if (e.key === 'ArrowUp') { active = Math.max(0, active - 1); render(); e.preventDefault(); }
			else if (e.key === 'Enter') { if (active >= 0) { fill(items[active]); } e.preventDefault(); }
			else if (e.key === 'Escape') { close(); }
		});
	}

	function init() { Array.prototype.forEach.call(document.querySelectorAll('.fv-people-search'), setup); }
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
