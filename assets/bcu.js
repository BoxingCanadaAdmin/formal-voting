/* Boxing Canada UI kit (bcu) 2.0, phones: one dark bar (menu, name of the page, notifications, account) and at most one row
   of drop-down choices under it, in every app. The same file ships in each plugin (keep the copies identical), next to bcu.css.
   On wider screens it does nothing. Not loaded by competition management and the scoring screens, which keep their own layout.

   What the bar shows comes from the page:
   - .bcu-appbar (the site header, hidden on phones): the other apps, English / Français, data-title and data-parent (the page,
     when nothing on it says so), and data-me = JSON about the person
     { name, initials, line, bell, bellUrl, items: [{ label, href }], out } or, signed out, { in: address of the sign-in }
   - data-bcu="title" (data-bcu-parent="…")   the name of the page; stays for screen readers
     data-bcu="sections"                      links or buttons that go in the menu as the app's sections
     data-bcu="choice" data-bcu-label="…"     tabs, a switch or a <select>: becomes one drop-down in the row
     data-bcu-fold                            on a choice: with the other filters behind one "Filters" choice (first option = all)
     data-bcu="grid" data-bcu-label="…"       buttons that can be on together, in parts with data-bcu-group="Men (kg)" data-bcu-short="M"
     data-bcu="more"                          links or buttons that go behind "…"
     data-bcu="open" data-bcu-label="…"       a part (a search, filters) that opens under the bar from "…"
     data-bcu="up"                            a link one level up: the bar's small line becomes that link
     data-bcu="hide"                          not needed on phones, the bar says it
     data-bcu-always                          also when it sits in a part that is closed
     data-bcu="no"                            leave this one where it is
     The kit's own parts need no data-bcu: .bcu-tabs are sections, .bcu-pills a choice, .bcu-title the title, .bcu-crumbs the
     way up, .bcu-head-end goes behind "…". A .bcu-seg needs data-bcu="choice" to leave the page.
     Everything stays in the page and keeps working: choosing here presses the page's own button.
   - or BCU.set({ title, parent, app, sections, choices, more, bell, account }) from a script (the Portal)
   - table.bcu-stack: each row becomes a card, with the column names beside the values
   A page in a frame of the Portal gives its choices to the Portal's row. */
(function () {
  'use strict';
  if (window.BCU) return;
  var mq = window.matchMedia('(max-width:767px)');
  var FR = { 'Menu': 'Menu', 'Close': 'Fermer', 'Other apps': 'Autres applications', 'Your account': 'Votre compte', 'Sign in': 'Se connecter', 'Sign out': 'Se déconnecter', 'Notifications': 'Notifications', 'More': 'Plus', 'Show': 'Afficher', 'Home page': 'Page d’accueil', 'Choose': 'Choisir', 'Filters': 'Filtres' };
  var ICON = { menu: 'M4 7h16M4 12h16M4 17h16', bell: 'M6 9a6 6 0 0 1 12 0c0 6 2 7 2 7H4s2-1 2-7M10 20a2 2 0 0 0 4 0', x: 'M6 6l12 12M18 6L6 18', down: 'M6 9l6 6 6-6', ok: 'M5 12l5 5L20 7', dots: 'M5 12h.01M12 12h.01M19 12h.01' };
  var given = {}, frame = null, open = '', group = null, back = null, last = '', lastOv = '', timer = 0, bar = null, ov = null, now = null;

  /* ---- small helpers ---- */
  function icon(k, s, w) { return '<svg width="' + s + '" height="' + s + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' + (w || 2) + '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' + ICON[k] + '"/></svg>'; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function all(root, q) { return Array.prototype.slice.call(root.querySelectorAll(q)); }
  function header() { return document.querySelector('.bcu-appbar'); }
  function lang() {
    var h = header(), on = h && h.querySelector('.bcu-lang [aria-current],.bcu-lang [aria-pressed="true"]');
    return ((on && on.getAttribute('lang')) || document.documentElement.lang || 'en').slice(0, 2) === 'fr' ? 'fr' : 'en';
  }
  function t(s) { return lang() === 'fr' ? FR[s] || s : s; }
  function isOn(e) { return e.classList.contains('is-on') || ['aria-current', 'aria-pressed', 'aria-selected', 'aria-checked'].some(function (a) { var v = e.getAttribute(a); return v && v !== 'false'; }); }
  function countOf(e) { var c = e.querySelector('.bcu-count,[data-count]'); return c ? parseInt(c.textContent, 10) || 0 : 0; }
  function textOf(e) {
    if (e.getAttribute('data-bcu-text')) return e.getAttribute('data-bcu-text');
    var c = e.cloneNode(true); all(c, '.bcu-count,[data-count],svg,script').forEach(function (x) { x.remove(); });
    return c.textContent.replace(/\s+/g, ' ').trim();
  }
  /* the name of a choice: data-bcu-label, or the words of the <label> around the <select> */
  function nameOf(e) {
    var l = e.getAttribute('data-bcu-label'); if (l !== null) return t(l);
    if (!e.matches('label')) return e.getAttribute('aria-label') || '';
    var c = e.cloneNode(true); all(c, 'select').forEach(function (x) { x.remove(); }); return c.textContent.replace(/\s+/g, ' ').trim();
  }
  function press(e) { return function () { e.click(); }; }
  var KIT = { 'bcu-tabs': 'sections', 'bcu-pills': 'choice', 'bcu-title': 'title', 'bcu-crumbs': 'crumbs', 'bcu-head-end': 'more' };
  function kind(e) { var k = e.getAttribute('data-bcu'), c; if (k) return k; for (c in KIT) if (e.classList.contains(c)) return KIT[c]; return ''; }
  function there(e) { var h = e.closest('.bcu-head'), p = h ? h.parentElement : e.parentElement; while (p && p !== document.body && getComputedStyle(p).display === 'contents') p = p.parentElement; return !e.hidden && (e.hasAttribute('data-bcu-always') || (!!p && p.getClientRects().length > 0)); }   // not in a part of the page that is closed

  /* ---- what the page has ---- */
  function rowsOf(e) {
    var s = e.matches('select') ? e : e.querySelector('select');
    if (s) return all(s, 'option').filter(function (o) { return !o.disabled && !o.hidden; }).map(function (o) {
      return { label: textOf(o), short: o.getAttribute('data-bcu-short') || '', on: o.selected, go: function () { s.value = o.value; s.dispatchEvent(new Event('input', { bubbles: true })); s.dispatchEvent(new Event('change', { bubbles: true })); } };
    });
    return (e.matches('a,button,label') ? [e] : all(e, 'a,button')).filter(function (b) { return !b.hidden && !b.disabled && (b === e || b.getAttribute('data-bcu') !== 'hide'); }).map(function (b) { return { label: textOf(b), on: isOn(b), count: countOf(b), go: press(b) }; });
  }
  function scan() {
    var p = { choices: [], more: [] };
    all(document, '[data-bcu],.' + Object.keys(KIT).join(',.')).forEach(function (e) {
      var k = kind(e), label = nameOf(e);
      if (k === 'title') { if (there(e)) { p.title = textOf(e); p.parent = e.getAttribute('data-bcu-parent') || ''; } return; }
      if (!there(e)) return;
      if (k === 'crumbs') { var me = e.querySelector('[aria-current]'); if (me) p.crumb = textOf(me); var up = all(e, 'a,button').pop(); if (up) p.up = { label: textOf(up), go: press(up) }; return; }
      if (k === 'up') { var a = e.matches('a,button') ? e : e.querySelector('a,button'); if (a) p.up = { label: textOf(a).replace(/^[←‹]\s*/, ''), go: press(a) }; return; }
      if (k === 'sections') p.sections = (p.sections || []).concat(rowsOf(e));
      else if (k === 'more') p.more = p.more.concat(rowsOf(e));
      else if (k === 'open') p.more.push({ label: label, on: e.classList.contains('bcu-shown'), go: function () { if (e.classList.toggle('bcu-shown')) { var f = e.querySelector('input,select,button'); if (f) f.focus(); e.scrollIntoView({ block: 'nearest' }); } } });
      else if (k === 'choice') {
        var r = rowsOf(e), cur = r.filter(function (x) { return x.on; })[0];
        if (r.length > 1) p.choices.push({ fold: e.hasAttribute('data-bcu-fold') ? 1 : 0, label: label, value: e.getAttribute('data-bcu-value') || (cur ? cur.short || cur.label : label), rows: r });
        else if (r.length && !cur) p.more = p.more.concat(r);
      } else if (k === 'grid') {
        var g = all(e, '[data-bcu-group]').map(function (x) { return { label: x.getAttribute('data-bcu-group'), short: x.getAttribute('data-bcu-short') || '', rows: rowsOf(x) }; });
        var ons = g.map(function (x) { return x.rows.filter(function (y) { return y.on; }).map(function (y) { return y.label; }); }), f = ons[0] && ons[0].length === 1 ? ons[0][0] : '';
        var v = f && isNaN(parseFloat(f)) && ons.every(function (o) { return o.length === 1 && o[0] === f; }) ? f   // "Overall" for men and for women
          : g.map(function (x, i) { var on = ons[i]; return on.length ? (x.short + ' ' + (on.length === x.rows.length && on.length > 1 ? on[on.length - 1] : on.length > 2 ? '(' + on.length + ')' : on.join(', '))).trim() : ''; }).filter(Boolean).join(' · ');
        p.choices.push({ label: label, value: e.getAttribute('data-bcu-value') || v || label, groups: g });
      }
    });
    return p;
  }
  function page() {
    var h = header(), s = scan(), p = {}, k, me = {};
    for (k in s) p[k] = s[k];
    for (k in given) if (given[k] !== undefined) p[k] = given[k];
    if (frame) { p.choices = (p.choices || []).concat(frame.choices || []); p.more = (p.more || []).concat(frame.more || []);
      if (frame.title && frame.title !== p.title) { p.parent = p.title; p.title = frame.title; }
      if (frame.up) p.up = frame.up;
    }
    var fold = (p.choices || []).filter(function (c) { return c.fold; });
    if (fold.length > 1) {   // several filters: one choice that says what is chosen
      var chosen = fold.filter(function (c) { return !c.rows[0].on; }).map(function (c) { return c.value; });
      p.choices = p.choices.filter(function (c) { return !c.fold; }).concat([{ label: t('Filters'), value: chosen.join(' · ') || t('Filters'), selects: fold }]);
    }
    try { me = h && h.getAttribute('data-me') ? JSON.parse(h.getAttribute('data-me')) : {}; } catch (e) { /* the bar shows without the person */ }
    var apps = h ? all(h, '.bcu-apps a').map(function (a) { return { label: textOf(a), on: isOn(a), href: a.href }; }) : [];
    var here = apps.filter(function (a) { return a.on; })[0];
    p.app = p.app || (here ? here.label : '');
    p.home = h && h.querySelector('.bcu-site'); p.logo = p.home && p.home.querySelector('img'); p.name = p.home ? textOf(p.home) : '';
    p.title = p.title || p.crumb || (h && (h.getAttribute('data-title-' + lang()) || h.getAttribute('data-title'))) || p.app || document.title.split(/ [–|-] /)[0];
    p.parent = (p.up && p.up.label) || p.parent || (h && h.getAttribute('data-parent')) || '';
    if (!p.parent && p.app && p.app !== p.title) p.parent = p.app;
    p.apps = apps.filter(function (a) { return !a.on; });
    var l = h && all(h, '.bcu-lang a,.bcu-lang button').filter(function (x) { return !isOn(x); })[0];
    p.other = l ? { label: l.title || textOf(l), short: textOf(l), go: press(l) } : null;
    if (!p.account && me.name) p.account = { name: me.name, initials: me.initials, line: me.line, rows: (me.items || []).concat(me.out ? [{ label: t('Sign out'), href: me.out, bad: 1 }] : []) };
    if (!p.account && me['in'] && p.signin === undefined) p.signin = { href: me['in'] };
    if (!p.bell && me.bellUrl) { var n = 0; try { n = +localStorage.getItem('bcu.bell.' + me.id) || 0; } catch (e) { /* private window */ } p.bell = { count: n, href: me.bellUrl }; }
    return p;
  }

  /* ---- drawing ---- */
  function row(r, i, where) {
    if (r.head) return '<div class="bcu-ph-head">' + esc(r.label) + '</div>';
    return '<button type="button" class="bcu-ph-row' + (r.on ? ' is-on' : '') + (r.bad ? ' is-bad' : '') + (r.sub ? ' is-sub' : '') + '"' + (r.on ? ' aria-current="true"' : '') + ' data-go="' + where + ':' + i + '"><span>' + esc(r.label) + '</span>' + (r.count ? '<b class="bcu-ph-n">' + r.count + '</b>' : '') + (r.on ? icon('ok', 18, 2.5) : '') + '</button>';
  }
  function drawBar(p) {
    var h = '<div class="bcu-ph-bar"><button type="button" class="bcu-ph-i" data-do="menu" aria-haspopup="dialog" aria-label="' + t('Menu') + '">' + icon('menu', 26);
    var n = (p.sections || []).reduce(function (a, s) { return a + (s.on ? 0 : s.count || 0); }, 0);
    h += (n ? '<b class="bcu-ph-n">' + n + '</b>' : '') + '</button>' + (p.up ? '<button type="button" data-do="up" ' : '<div ') + 'class="bcu-ph-name">' + (p.parent ? '<small>' + (p.up ? '‹ ' : '') + esc(p.parent) + '</small>' : '') + '<strong' + (p.title.length > 24 ? ' class="is-long"' : '') + '>' + esc(p.title) + '</strong>' + (p.up ? '</button>' : '</div>');
    var c = p.choices || [], m = p.more || [], dots = m.length ? function (cls) { return '<button type="button" class="' + cls + '" data-do="more" aria-haspopup="dialog" aria-label="' + t('More') + '">' + icon('dots', 22, 3.5) + '</button>'; } : null;
    if (dots && !c.length) h += dots('bcu-ph-i');   // no row only for this
    if (p.account) {
      if (p.bell) h += '<button type="button" class="bcu-ph-i" data-do="bell" aria-label="' + t('Notifications') + (p.bell.count ? ', ' + p.bell.count : '') + '">' + icon('bell', 24) + (p.bell.count ? '<b class="bcu-ph-n">' + p.bell.count + '</b>' : '') + '</button>';
      h += '<button type="button" class="bcu-ph-i" data-do="account" aria-haspopup="dialog" aria-label="' + t('Your account') + '"><span class="bcu-ph-me">' + esc(p.account.initials || '·') + '</span></button>';
    } else {
      if (p.other) h += '<button type="button" class="bcu-ph-i bcu-ph-lang" data-do="lang" aria-label="' + esc(p.other.label) + '">' + esc(p.other.short) + '</button>';
      if (p.signin) h += '<button type="button" class="bcu-ph-in" data-do="signin">' + t('Sign in') + '</button>';
    }
    h += '</div>';
    if (c.length) {
      h += '<div class="bcu-ph-choices' + (c.length > 3 ? ' is-many' : '') + '">' + c.map(function (x, i) { return '<button type="button" class="bcu-ph-c" style="flex-shrink:' + (x.value.length > 13 ? 1000 : 1) + '" data-do="c' + i + '" aria-haspopup="dialog" aria-label="' + esc(x.label && x.label !== x.value ? x.label + ': ' + x.value : x.value) + '"><span>' + esc(x.value) + '</span>' + icon('down', 14, 2.5) + '</button>'; }).join('');
      h += (dots ? dots('bcu-ph-c bcu-ph-more') : '') + '</div>';
    }
    return h;
  }
  function drawMenu(p) {
    var h = '<div class="bcu-ph-menu" role="dialog" aria-modal="true" aria-label="' + t('Menu') + '"><div class="bcu-ph-bar"><button type="button" class="bcu-ph-i" data-do="close" aria-label="' + t('Close') + '">' + icon('x', 24) + '</button>';
    h += '<button type="button" class="bcu-ph-site" data-do="home" title="' + t('Home page') + '">' + (p.logo ? '<img src="' + esc(p.logo.src) + '" alt="">' : '') + '<span>' + esc(p.name) + '</span></button></div><div class="bcu-ph-list">';
    if (p.sections && p.sections.length) {
      if (p.app) h += '<div class="bcu-ph-head">' + esc(p.app) + '</div>';
      p.sections.forEach(function (s, i) {
        if (!s.items) { h += row(s, i, 's'); return; }
        var on = group === null ? !!s.on : group === i;
        h += '<button type="button" class="bcu-ph-row is-group" aria-expanded="' + on + '" data-group="' + i + '"><span>' + esc(s.label) + '</span>' + (s.count ? '<b class="bcu-ph-n">' + s.count + '</b>' : '') + icon('down', 18, 2.2) + '</button>';
        if (on) h += '<div class="bcu-ph-sub">' + s.items.map(function (x, j) { return row(x, i + '.' + j, 's'); }).join('') + '</div>';
      });
    }
    if (p.apps.length) h += '<div class="bcu-ph-head">' + (p.app ? t('Other apps') : 'Boxing Canada') + '</div><div class="bcu-ph-apps">' + p.apps.map(function (a, i) { return '<button type="button" data-go="a:' + i + '">' + esc(a.label) + '</button>'; }).join('') + '</div>';
    return h + '</div></div>';
  }
  function drawSheet(title, body) {
    return '<div class="bcu-ph-dim" data-do="close"></div><div class="bcu-ph-sheet" role="dialog" aria-modal="true" aria-label="' + esc(title) + '"><div class="bcu-ph-top"><strong>' + esc(title) + '</strong><button type="button" class="bcu-ph-i" data-do="close" aria-label="' + t('Close') + '">' + icon('x', 22) + '</button></div><div class="bcu-ph-body">' + body + '</div></div>';
  }
  function drawOpen(p) {
    if (open === 'menu') return drawMenu(p);
    if (open === 'more') return p.more && p.more.length ? drawSheet(t('More'), p.more.map(function (r, i) { return row(r, i, 'm'); }).join('')) : '';
    if (open === 'account') {
      if (!p.account) return '';
      var a = p.account;
      return drawSheet(a.name, (a.line ? '<p class="bcu-ph-line">' + esc(a.line) + '</p>' : '') + accountRows(p).map(function (r, i) { return row(r, i, 'u'); }).join(''));
    }
    var c = open.charAt(0) === 'c' && (p.choices || [])[+open.slice(1)];
    if (!c) return '';
    if (c.selects) return drawSheet(c.label, c.selects.map(function (f, i) {
      return '<label class="bcu-ph-f"><span>' + esc(f.label) + '</span><select data-pick="' + open.slice(1) + '.' + i + '">' + f.rows.map(function (r, j) { return '<option value="' + j + '"' + (r.on ? ' selected' : '') + '>' + esc(r.label) + '</option>'; }).join('') + '</select></label>';
    }).join('') + '<button type="button" class="bcu-ph-show" data-do="close">' + t('Show') + '</button>');
    if (!c.groups) return drawSheet(c.label || t('Choose'), c.rows.map(function (r, i) { return row(r, i, open); }).join(''));
    return drawSheet(c.label || t('Choose'), c.groups.map(function (g, i) {
      return '<div class="bcu-ph-gh">' + esc(g.label) + '</div><div class="bcu-ph-grid">' + g.rows.map(function (r, j) { return '<button type="button" aria-pressed="' + !!r.on + '" data-go="' + open + ':' + i + '.' + j + '">' + esc(r.label) + '</button>'; }).join('') + '</div>';
    }).join('') + '<button type="button" class="bcu-ph-show" data-do="close">' + t('Show') + '</button>');
  }
  function accountRows(p) {
    var r = (p.account.rows || []).slice(), at = r.length;
    if (p.other) { while (at && r[at - 1].bad) at--; r.splice(at, 0, { label: p.other.label, go: p.other.go }); }
    return r;
  }

  /* table.bcu-stack: a card per row on phones, each value with the name of its column */
  function stack() {
    all(document, 'table.bcu-stack').forEach(function (tb) {
      var th = all(tb, 'thead th').map(textOf);
      all(tb, 'tbody tr').forEach(function (tr) { if (tr.cells.length === th.length) all(tr, 'td').forEach(function (td, i) { if (i && td.getAttribute('data-th') !== th[i]) td.setAttribute('data-th', th[i]); }); });
    });
  }
  function draw() {
    timer = 0;
    var on = mq.matches, root = document.documentElement;
    if (on) stack();
    if (window.parent !== window) {
      // in a frame: the page around it draws the row, when it is one of ours
      var P = null; try { P = window.parent.BCU; } catch (e) { P = null; }
      if (!P || !P.frame) { root.classList.remove('bcu-on'); return; }
      root.classList.toggle('bcu-on', on);
      if (on) {
        var s = scan(), sec = s.sections, one = sec && sec.filter(function (x) { return x.on; })[0]; delete s.sections;
        if (sec && sec.length > 1) s.choices.unshift({ label: t('Show'), value: one ? one.label : t('Choose'), rows: sec });   // the menu is the Portal's
        var sig = JSON.stringify(s); if (sig !== last) { last = sig; P.frame(window, s); }
      } else if (last) { last = ''; P.frame(window, null); }
      return;
    }
    var h = header();
    on = on && !!h && h.style.display !== 'none';
    root.classList.toggle('bcu-on', on);
    if (!on) { if (bar) { bar.remove(); bar = null; last = ''; root.style.removeProperty('--bcu-top'); } if (ov) shut(); return; }
    now = page();
    var html = drawBar(now);
    if (!bar) { bar = document.createElement('div'); bar.id = 'bcu-phone'; bar.setAttribute('role', 'banner'); bar.setAttribute('data-i18n-skip', ''); bar.setAttribute('data-no-tr', ''); bar.addEventListener('click', tap); last = ''; }
    if (bar.parentNode !== document.body || (bar !== document.body.firstElementChild && !document.body.contains(bar))) document.body.insertBefore(bar, document.body.firstChild);
    if (html !== last) {
      var f = bar.contains(document.activeElement) ? document.activeElement.getAttribute('data-do') : '';
      last = html; bar.innerHTML = html;
      if (f) { f = bar.querySelector('[data-do="' + f + '"]'); if (f) f.focus(); }
      root.style.setProperty('--bcu-top', bar.offsetHeight + 'px');
    }
    if (open) drawOv();
  }
  function drawOv() {
    var html = drawOpen(now);
    if (!html) { shut(); return; }
    if (html === lastOv && ov) return;
    var top = 0, foc = '', list;
    if (!ov) { ov = document.createElement('div'); ov.id = 'bcu-over'; ov.setAttribute('data-i18n-skip', ''); ov.setAttribute('data-no-tr', ''); ov.addEventListener('click', tap); ov.addEventListener('change', pick); document.body.appendChild(ov); document.documentElement.classList.add('bcu-lock'); }
    else { list = ov.querySelector('.bcu-ph-list,.bcu-ph-body'); top = list ? list.scrollTop : 0; var a = document.activeElement; if (ov.contains(a)) foc = a.getAttribute('data-go') ? '[data-go="' + a.getAttribute('data-go') + '"]' : a.getAttribute('data-group') ? '[data-group="' + a.getAttribute('data-group') + '"]' : a.getAttribute('data-pick') ? '[data-pick="' + a.getAttribute('data-pick') + '"]' : ''; }
    lastOv = html; ov.innerHTML = html;
    list = ov.querySelector('.bcu-ph-list,.bcu-ph-body'); if (list) list.scrollTop = top;
    var f = (foc && ov.querySelector(foc)) || ov.querySelector('[data-do="close"]:not(.bcu-ph-dim)'); if (f) f.focus({ preventScroll: true });
  }
  function show(what) { back = document.activeElement && document.activeElement.getAttribute('data-do'); open = what; group = null; draw(); }
  function shut() {
    open = ''; lastOv = ''; group = null;
    if (ov) { ov.remove(); ov = null; }
    document.documentElement.classList.remove('bcu-lock');
    var b = back && bar && bar.querySelector('[data-do="' + back + '"]'); back = null; if (b) b.focus({ preventScroll: true });
  }
  function run(r) { if (!r) return; if (r.go) r.go(); else if (r.href) window.location.href = r.href; }
  function pick(e) {
    var k = (e.target.getAttribute('data-pick') || '').split('.'); if (k.length < 2) return;
    run(now.choices[+k[0]].selects[+k[1]].rows[+e.target.value]); lastOv = ''; later();
  }
  function tap(e) {
    var b = e.target.closest('[data-do],[data-go],[data-group]'); if (!b) return;
    var d = b.getAttribute('data-do'), g = b.getAttribute('data-go'), i;
    if (b.hasAttribute('data-group')) { i = +b.getAttribute('data-group'); var opened = b.getAttribute('aria-expanded') === 'true'; group = opened ? -1 : i; draw(); return; }
    if (d === 'close') shut();
    else if (d === 'lang') run(now.other);
    else if (d === 'up') run(now.up);
    else if (d === 'signin') run(now.signin);
    else if (d === 'bell') run(now.bell);
    else if (d === 'home') { shut(); if (now.home) now.home.click(); }
    else if (d) show(d);
    else if (g) {
      g = g.split(':'); i = g[1].split('.');
      if (g[0].charAt(0) === 'c') {
        var c = now.choices[+g[0].slice(1)];
        if (c.groups) { run(c.groups[+i[0]].rows[+i[1]]); later(); return; }   // several can be on: the sheet stays open
        shut(); run(c.rows[+i[0]]);
      } else {
        var r = g[0] === 's' ? (i.length > 1 ? now.sections[+i[0]].items[+i[1]] : now.sections[+i[0]]) : g[0] === 'a' ? now.apps[+i[0]] : g[0] === 'm' ? now.more[+i[0]] : accountRows(now)[+i[0]];
        back = null; shut(); run(r);
      }
      later();
    }
  }
  document.addEventListener('keydown', function (e) {
    if (!ov) return;
    if (e.key === 'Escape') { e.stopPropagation(); shut(); return; }
    if (e.key !== 'Tab') return;
    var f = all(ov, 'button,select'), a = document.activeElement; if (!f.length) return;
    if (e.shiftKey && (a === f[0] || !ov.contains(a))) { e.preventDefault(); f[f.length - 1].focus(); } else if (!e.shiftKey && (a === f[f.length - 1] || !ov.contains(a))) { e.preventDefault(); f[0].focus(); }
  }, true);
  function later() { if (!timer) timer = setTimeout(draw, 30); }

  window.BCU = {
    phone: function () { return mq.matches; },
    set: function (p) { given = p || {}; later(); },
    frame: function (w, p) { if (p) { frame = p; frame.w = w; } else if (frame && frame.w === w) frame = null; later(); },
    draw: draw, close: function () { shut(); }
  };
  if (window.parent !== window) window.addEventListener('pagehide', function () { try { window.parent.BCU.frame(window, null); } catch (e) { /* another website */ } });
  if (mq.addEventListener) mq.addEventListener('change', draw); else mq.addListener(draw);
  document.addEventListener('change', later);
  function watch() {
    draw();
    new MutationObserver(function (list) { for (var i = 0; i < list.length; i++) { var x = list[i].target; if (!(bar && bar.contains(x)) && !(ov && ov.contains(x))) { later(); return; } } })
      .observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['aria-current', 'aria-pressed', 'aria-selected', 'hidden', 'class', 'style', 'data-bcu', 'data-bcu-value', 'data-bcu-parent', 'data-me'] });
  }
  if (document.body && header()) draw();   // right away, so the wide header doesn't flash
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', watch); else watch();
})();
