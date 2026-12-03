/* Boxing Canada Committees — membership card scanning (fill in a new member, check in at a meeting). */
(function () {
	'use strict';
	var C = window.FV_CARDS;
	if (!C) { return; }

	function post(data) {
		data.action = 'fv_card';
		data._wpnonce = C.nonce;
		return fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams(data) })
			.then(function (r) { return r.json(); })
			.catch(function () { return { success: false, data: C.t.failed }; });
	}
	function scan(onCode, onCancel) {
		if (!window.BCPCardScanner) { onCancel && onCancel(C.t.failed); return; }
		window.BCPCardScanner.open({ title: C.t.title, onCode: onCode, onCancel: onCancel });
	}
	function setField(form, name, value) {
		var f = form.querySelector('[name="' + name + '"]');
		if (f && value) { f.value = value; f.dispatchEvent(new Event('input', { bubbles: true })); }
	}
	function note(el, text, tone) {
		el.textContent = text;
		el.style.color = tone === 'bad' ? '#b32d2e' : tone === 'warn' ? '#996800' : tone === 'ok' ? '#007017' : '';
		el.style.fontWeight = '600';
	}
	function markPresent(voterId) {
		var inp = document.querySelector('form input[name="action"][value="fv_toggle_present"] ~ input[name="voter_id"][value="' + voterId + '"]');
		var form = inp && inp.form;
		if (!form) { return; }
		var btn = form.querySelector('.fv-present-btn');
		var on = form.querySelector('input[name="on"]');
		if (btn) { btn.classList.add('is-on'); btn.setAttribute('aria-pressed', 'true'); btn.innerHTML = '&#10003;'; }
		if (on) { on.value = '0'; }
	}

	document.addEventListener('click', function (e) {
		var fill = e.target.closest && e.target.closest('.fv-card-fill');
		if (fill) {
			e.preventDefault();
			var form = fill.closest('form'), out = form.querySelector('.fv-card-note');
			scan(function (code) {
				note(out, C.t.checking);
				post({ op: 'fill', committee_id: fill.getAttribute('data-committee'), code: code }).then(function (r) {
					if (!r.success) { note(out, r.data, 'bad'); return; }
					var d = r.data;
					setField(form, 'name', d.name);
					setField(form, 'email', d.email);
					setField(form, 'province', d.province);
					note(out, d.message + ' ' + C.t.filled, d.current ? 'ok' : 'warn');
				});
			});
			return;
		}
		var chk = e.target.closest && e.target.closest('.fv-card-checkin');
		if (chk) {
			e.preventDefault();
			var log = document.querySelector('.fv-card-log');
			var add = function (text, tone) {
				if (!log) { return; }
				var li = document.createElement('li');
				note(li, text, tone);
				log.insertBefore(li, log.firstChild);
			};
			var next = function () {
				scan(function (code) {
					add(C.t.checking);
					var pending = log && log.firstChild;
					post({ op: 'checkin', meeting_id: chk.getAttribute('data-meeting'), code: code }).then(function (r) {
						if (pending && pending.parentNode) { pending.parentNode.removeChild(pending); }
						if (!r.success) { add(r.data, 'bad'); }
						else { add(r.data.message, r.data.tone); if (r.data.voterId) { markPresent(r.data.voterId); } }
						setTimeout(next, 1200);   // keep scanning: one person after another at the door
					});
				}, function () { add(C.t.stopped); });
			};
			next();
		}
	});
}());
