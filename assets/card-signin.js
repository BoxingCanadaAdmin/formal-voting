/* Boxing Canada Committees — sign in to a committee or meeting page with a membership card. */
(function () {
	'use strict';
	var C = window.FV_CARD_SIGNIN;
	if (!C) { return; }
	document.addEventListener('click', function (e) {
		var b = e.target.closest ? e.target.closest('.fv-card-signin-btn') : null;
		if (!b) { return; }
		e.preventDefault();
		var note = b.parentNode.querySelector('.fv-card-signin-note');
		function say(t, tone) { if (note) { note.textContent = t; note.className = 'fv-card-signin-note fv-meta' + (tone ? ' is-' + tone : ''); } }
		if (!window.BCPCardScanner) { say(C.t.failed, 'bad'); return; }
		window.BCPCardScanner.open({
			title: C.t.title,
			onCode: function (code) {
				say(C.t.checking);
				b.disabled = true;
				// On a meeting's page, the committee sign-in button signs in to that meeting too.
				var mid = b.getAttribute('data-meeting');
				if (!mid || mid === '0') { mid = new URL(window.location.href).searchParams.get('fv_meeting') || '0'; }
				var body = new URLSearchParams({ action: 'fv_card_signin', _wpnonce: C.nonce, code: code, committee_id: b.getAttribute('data-committee'), meeting_id: mid });
				fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: body })
					.then(function (r) { return r.json(); })
					.then(function (j) {
						b.disabled = false;
						if (j && j.success) {
							say(j.data.message, 'ok');
							var u = new URL(window.location.href); u.searchParams.delete('fv_msg'); u.hash = 'fv';
							setTimeout(function () { window.location.replace(u.toString()); }, 700);
						} else {
							say((j && j.data) ? j.data : C.t.failed, 'bad');
						}
					})
					.catch(function () { b.disabled = false; say(C.t.failed, 'bad'); });
			}
		});
	});
})();
