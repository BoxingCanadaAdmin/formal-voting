/* Boxing Canada Committees — "Translate" buttons between English and French fields. */
(function () {
	var C = window.FVTranslate;
	if (!C || !C.enabled) { return; }
	var T = C.i18n;

	function fieldsOf(scope) {
		return Array.prototype.filter.call(scope.querySelectorAll('textarea[name$="_fr"], input[type="text"][name$="_fr"], input:not([type])[name$="_fr"]'), function (el) {
			return !el.disabled && !el.readOnly;
		});
	}

	function partner(fr) {
		var base = fr.name.slice(0, -3), scope = fr.form || document;
		var el = scope.querySelector('[name="' + base + '"]');
		return el && (el.tagName === 'TEXTAREA' || el.tagName === 'INPUT') && !el.disabled && !el.readOnly ? el : null;
	}

	function note(target) {
		var n = target.parentNode.querySelector('.fv-tr-note[data-for="' + target.name + '"]');
		if (!n) {
			n = document.createElement('span');
			n.className = 'fv-tr-note';
			n.setAttribute('data-for', target.name);
			n.textContent = T.review;
			target.insertAdjacentElement('afterend', n);
			target.addEventListener('input', function once() { n.remove(); target.removeEventListener('input', once); });
		}
	}

	function run(btn, src, dst, from) {
		var text = src.value;
		if (!text.trim()) { window.alert(T.empty); return; }
		if (dst.value.trim() && !window.confirm(from === 'en' ? T.replaceFr : T.replaceEn)) { return; }
		var label = btn.textContent;
		btn.disabled = true; btn.textContent = T.working;
		var body = new URLSearchParams();
		body.append('action', 'fv_translate'); body.append('nonce', C.nonce); body.append('from', from); body.append('text', text);
		fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (j && j.success) {
					dst.value = j.data.text;
					note(dst);
				} else {
					window.alert((j && j.data && j.data.message) || 'Translation failed.');
				}
			})
			.catch(function () { window.alert('Translation failed: no answer from the server.'); })
			.then(function () { btn.disabled = false; btn.textContent = label; });
	}

	function button(label, title) {
		var b = document.createElement('button');
		b.type = 'button'; b.className = 'button button-small fv-tr-btn'; b.textContent = label; b.title = title || label;
		return b;
	}

	fieldsOf(document).forEach(function (fr) {
		var en = partner(fr);
		if (!en || fr.dataset.fvTr) { return; }
		fr.dataset.fvTr = '1';
		var bar = document.createElement('div');
		bar.className = 'fv-tr';
		var toFr = button(T.toFr), toEn = button(T.toEn);
		toFr.addEventListener('click', function () { run(toFr, en, fr, 'en'); });
		toEn.addEventListener('click', function () { run(toEn, fr, en, 'fr'); });
		bar.appendChild(toFr); bar.appendChild(toEn);
		var grid = fr.parentNode.classList.contains('fv-bi') && en.parentNode === fr.parentNode ? fr.parentNode : null;
		if (grid) { grid.classList.add('fv-bi-tr'); }
		fr.insertAdjacentElement('beforebegin', bar);
		// Candidate names are not translated.
		if (en.name === 'options' && en.form) {
			var sync = function () {
				var t = en.form.querySelector('input[name="ballot_type"]:checked');
				bar.hidden = !!(t && t.value === 'election');
			};
			Array.prototype.forEach.call(en.form.querySelectorAll('input[name="ballot_type"]'), function (r) { r.addEventListener('change', sync); });
			sync();
		}
	});
})();
