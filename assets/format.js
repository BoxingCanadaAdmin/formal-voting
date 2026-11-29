/* Boxing Canada Committees — formatting toolbar for item text, motions, notes and suggestions. */
(function () {
	var L = (document.documentElement.lang || '').toLowerCase().indexOf('fr') === 0 || (document.querySelector('.fv[lang="fr"]') !== null) ? 'fr' : 'en';
	var T = {
		en: { link: 'Link', bold: 'Bold', ul: '• List', ol: '1. List', help: '?', text: 'Link text', url: 'https://…', insert: 'Insert link', cancel: 'Cancel',
			tip: 'Formatting: [link text](https://…) makes a link (web addresses become links by themselves); **bold**; start lines with "- " for bullets or "1. " for a numbered list; a blank line starts a new paragraph.' },
		fr: { link: 'Lien', bold: 'Gras', ul: '• Liste', ol: '1. Liste', help: '?', text: 'Texte du lien', url: 'https://…', insert: 'Insérer le lien', cancel: 'Annuler',
			tip: 'Mise en forme : [texte](https://…) crée un lien (les adresses web deviennent des liens automatiquement); **gras**; commencez les lignes par « - » pour une liste à puces ou « 1. » pour une liste numérotée; une ligne vide commence un nouveau paragraphe.' }
	}[L];
	var NAMES = /^(description|motion_text|amended_text|notes|body|fv_note|fv_sg_body|fv_sg_motion)(_fr)?$/;

	function replaceSel(ta, before, after, placeholder) {
		var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value, sel = v.slice(s, e) || placeholder || '';
		ta.value = v.slice(0, s) + before + sel + after + v.slice(e);
		ta.focus();
		ta.selectionStart = s + before.length;
		ta.selectionEnd = s + before.length + sel.length;
		ta.dispatchEvent(new Event('input', { bubbles: true }));
	}

	function listify(ta, ordered) {
		var v = ta.value, s = ta.selectionStart, e = ta.selectionEnd;
		var a = v.lastIndexOf('\n', s - 1) + 1, b = v.indexOf('\n', e); if (b < 0) { b = v.length; }
		var lines = v.slice(a, b).split('\n'), n = 0;
		var all = lines.every(function (l) { return !l.trim() || (ordered ? /^\s*\d+[.)]\s/.test(l) : /^\s*[-*•]\s/.test(l)); });
		var out = lines.map(function (l) {
			var bare = l.replace(/^\s*(?:[-*•]|\d+[.)])\s+/, '');
			if (!l.trim()) { return l; }
			if (all) { return bare; }
			n++; return (ordered ? n + '. ' : '- ') + bare;
		}).join('\n');
		ta.value = v.slice(0, a) + out + v.slice(b);
		ta.focus(); ta.selectionStart = a; ta.selectionEnd = a + out.length;
		ta.dispatchEvent(new Event('input', { bubbles: true }));
	}

	function btn(label, title) {
		var b = document.createElement('button');
		b.type = 'button'; b.className = 'fv-fmt-btn'; b.textContent = label; b.title = title || label;
		return b;
	}

	function setup(ta) {
		if (ta.dataset.fvFmt || ta.readOnly || ta.disabled) { return; }
		ta.dataset.fvFmt = '1';
		var wrap = document.createElement('div'); wrap.className = 'fv-fmtwrap';
		ta.parentNode.insertBefore(wrap, ta);
		var bar = document.createElement('div'); bar.className = 'fv-fmtbar'; bar.setAttribute('role', 'toolbar');
		var bl = btn('🔗 ' + T.link), bb = btn('B', T.bold), bu = btn(T.ul), bo = btn(T.ol), bh = btn(T.help, T.tip);
		bb.style.fontWeight = '700';
		[bl, bb, bu, bo, bh].forEach(function (x) { bar.appendChild(x); });
		var pop = document.createElement('div'); pop.className = 'fv-fmtpop'; pop.hidden = true;
		var it = document.createElement('input'); it.type = 'text'; it.placeholder = T.text;
		var iu = document.createElement('input'); iu.type = 'url'; iu.placeholder = T.url;
		var ok = btn(T.insert), no = btn(T.cancel);
		[it, iu, ok, no].forEach(function (x) { pop.appendChild(x); });
		var tip = document.createElement('div'); tip.className = 'fv-fmttip'; tip.hidden = true; tip.textContent = T.tip;
		wrap.appendChild(bar); wrap.appendChild(pop); wrap.appendChild(tip); wrap.appendChild(ta);
		var saved = [0, 0];
		bl.addEventListener('click', function () {
			saved = [ta.selectionStart, ta.selectionEnd];
			it.value = ta.value.slice(saved[0], saved[1]); iu.value = '';
			pop.hidden = false; (it.value ? iu : it).focus();
		});
		function insert() {
			var url = iu.value.trim(); if (!url) { iu.focus(); return; }
			if (!/^(https?:\/\/|mailto:)/i.test(url)) { url = (url.indexOf('@') > 0 ? 'mailto:' : 'https://') + url; }
			var text = it.value.trim() || url;
			ta.selectionStart = saved[0]; ta.selectionEnd = saved[1];
			pop.hidden = true;
			replaceSel(ta, '', '', ''); // focus + restore selection
			var v = ta.value, md = '[' + text.replace(/[\[\]]/g, '') + '](' + url.replace(/[\s)]/g, '') + ')';
			ta.value = v.slice(0, saved[0]) + md + v.slice(saved[1]);
			ta.selectionStart = ta.selectionEnd = saved[0] + md.length;
			ta.dispatchEvent(new Event('input', { bubbles: true }));
		}
		ok.addEventListener('click', insert);
		[it, iu].forEach(function (x) { x.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); insert(); } if (e.key === 'Escape') { pop.hidden = true; ta.focus(); } }); });
		no.addEventListener('click', function () { pop.hidden = true; ta.focus(); });
		bb.addEventListener('click', function () { replaceSel(ta, '**', '**', T.bold); });
		bu.addEventListener('click', function () { listify(ta, false); });
		bo.addEventListener('click', function () { listify(ta, true); });
		bh.addEventListener('click', function () { tip.hidden = !tip.hidden; });
	}

	function run() {
		Array.prototype.forEach.call(document.querySelectorAll('textarea[name]'), function (ta) {
			if (NAMES.test(ta.name)) { setup(ta); }
		});
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
})();
