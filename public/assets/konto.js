/* GRAJ Z M2 FILMS · konta kin: logowanie (miasto -> kino -> hasło), zgłoszenie kina z potwierdzeniem e-maila,
   reset hasła, panel wyników. Bez zależności. */
(function () {
  var root = document.querySelector('.gl');
  var API = root.getAttribute('data-api') || 'api/';
  var KINA = window.KINA || {};
  var EXTRA = {};            // confirmed cities/cinemas outside M2's list (from the API)
  var dlg = document.getElementById('f-dlg');
  var box = dlg.querySelector('.f-dlg__box');
  var lastFocus = null, user = null;
  function $(s, el) { return (el || document).querySelector(s); }
  function $$(s, el) { return Array.prototype.slice.call((el || document).querySelectorAll(s)); }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function pct(v) { return (v > 0 ? '+' : v < 0 ? '−' : '') + Math.abs(v).toFixed(1).replace('.', ',') + '%'; }
  function plural(n, one, few, many) { var d = n % 10, h = n % 100; return n + ' ' + (n === 1 ? one : (d >= 2 && d <= 4 && (h < 12 || h > 14)) ? few : many); }
  function widzow(n) { return plural(n, 'widz', 'widzów', 'widzów'); }
  function seansow(n) { return plural(n, 'seans', 'seanse', 'seansów'); }

  function call(action, body) {
    var opt = body === undefined ? { credentials: 'same-origin' } :
      { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Piesiul': '1' }, body: JSON.stringify(body) };
    return fetch(API + action, opt).then(function (r) {
      return r.json().catch(function () { return { ok: false, blad: 'Serwer nie odpowiada poprawnie. Odśwież stronę.' }; });
    }, function () { return { ok: false, blad: 'Brak połączenia. Sprawdź internet i spróbuj jeszcze raz.' }; });
  }

  /* ---------- selects: city -> cinema ---------- */
  function cityList() { var c = Object.keys(KINA); Object.keys(EXTRA).forEach(function (x) { if (c.indexOf(x) < 0) c.push(x); }); return c.sort(function (a, b) { return a.localeCompare(b, 'pl'); }); }
  function fillCities(sel, withOther) {
    var keep = sel.value, h = '<option value="">Wybierz miasto</option>';
    (withOther ? Object.keys(KINA).sort(function (a, b) { return a.localeCompare(b, 'pl'); }) : cityList()).forEach(function (c) { h += '<option value="' + esc(c) + '">' + esc(c) + '</option>'; });
    if (withOther) h += '<option value="__inne">Mojej miejscowości nie ma na liście</option>';
    sel.innerHTML = h; sel.value = keep;
  }
  function fillCinemas(citySel, cinSel, withOther) {
    var c = citySel.value, keep = cinSel.value, seen = {};
    var h = '<option value="">' + (c ? 'Wybierz kino' : 'Najpierw wybierz miasto') + '</option>';
    (KINA[c] || []).map(function (k) { return k[0]; }).concat(EXTRA[c] || []).forEach(function (n) {
      if (seen[n]) return; seen[n] = 1; h += '<option value="' + esc(n) + '">' + esc(n) + '</option>';
    });
    if (withOther && c) h += '<option value="__inne">Nie ma mojego kina na liście</option>';
    cinSel.innerHTML = h; cinSel.disabled = !c; if (keep) cinSel.value = keep;
  }
  $$('[data-city]').forEach(function (s) { fillCities(s, s.hasAttribute('data-other')); });
  call('spoza-listy').then(function (r) {
    if (!r.ok) return; EXTRA = r.kina || {};
    $$('[data-city]:not([data-other])').forEach(function (s) { fillCities(s, false); });
  });

  /* ---------- dialog ---------- */
  var outside = $$('body > *').filter(function (n) { return n !== dlg && !n.contains(dlg); }).concat($$('.gl > *').filter(function (n) { return n !== dlg; }));
  function show(mode, e) {
    if (e) e.preventDefault();
    closeMenu();
    if (dlg.hidden) lastFocus = document.activeElement;
    $$('.f-form', dlg).forEach(function (f) { var on = f.getAttribute('data-form') === mode; f.hidden = !on; if (on) { clearErrors(f); box.setAttribute('aria-labelledby', f.querySelector('h2').id); } });
    dlg.hidden = false; document.documentElement.classList.add('f-lock');
    outside.forEach(function (n) { n.setAttribute('inert', ''); });
    var first = $('[data-form="' + mode + '"] select:not([disabled]), [data-form="' + mode + '"] input', dlg);
    if (mode === 'register' && rf.elements.kino.value && rf.elements.kino.value !== '__inne' && !rf.elements.email.value) first = rf.elements.email;
    setTimeout(function () { if (first) first.focus(); }, 30);
  }
  function hide(focusTo) {
    dlg.hidden = true; document.documentElement.classList.remove('f-lock');
    outside.forEach(function (n) { n.removeAttribute('inert'); });
    var t = focusTo || lastFocus;
    if (t && t.offsetParent !== null) t.focus(); else if (focusTo) focusTo.focus();
  }
  function focusables() { return $$('a[href],button,input,select', box).filter(function (n) { return !n.disabled && n.getClientRects().length; }); }
  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-login],[data-register],[data-forgot],[data-close],[data-logout]');
    if (!t) return;
    if (t.hasAttribute('data-login')) show('login', e);
    else if (t.hasAttribute('data-register')) show('register', e);
    else if (t.hasAttribute('data-forgot')) show('forgot', e);
    else if (t.hasAttribute('data-close')) { e.preventDefault(); hide(); }
    else if (t.hasAttribute('data-logout')) { e.preventDefault(); call('wyloguj', {}).then(function () { setUser(null); window.scrollTo(0, 0); $('#e-hero').focus(); }); }
  }, true);
  document.addEventListener('keydown', function (e) {
    if (dlg.hidden) return;
    if (e.key === 'Escape') { e.preventDefault(); hide(); }
    if (e.key === 'Tab') {   // focus stays inside the dialog
      var f = focusables(); if (!f.length) return;
      var i = f.indexOf(document.activeElement);
      if (e.shiftKey && i <= 0) { e.preventDefault(); f[f.length - 1].focus(); }
      else if (!e.shiftKey && (i === -1 || i === f.length - 1)) { e.preventDefault(); f[0].focus(); }
    }
  });
  // keep the focused field visible above the phone keyboard
  box.addEventListener('focusin', function (e) { if (window.innerWidth < 700 && /INPUT|SELECT/.test(e.target.tagName)) setTimeout(function () { e.target.scrollIntoView({ block: 'center', behavior: 'smooth' }); }, 250); });

  function clearErrors(form) {
    $$('.f-err,.f-ok', form).forEach(function (n) { n.textContent = ''; });
    $$('[aria-invalid]', form).forEach(function (n) { n.classList.remove('gl-input--error', 'gl-select--error'); n.removeAttribute('aria-invalid'); });
  }
  function fieldError(form, name, msg) {
    var el = form.elements[name], err = $('[data-err="' + name + '"]', form);
    if (err) err.textContent = msg;
    if (el && el.classList) { el.classList.add(el.tagName === 'SELECT' ? 'gl-select--error' : 'gl-input--error'); el.setAttribute('aria-invalid', 'true'); }
    return el;
  }
  function formError(form, msg) { var n = $('[data-err="form"]', form); n.textContent = msg; return n; }
  function busy(form, on) { form.dataset.busy = on ? '1' : ''; var b = $('button[type=submit]', form); b.setAttribute('aria-disabled', on ? 'true' : 'false'); b.classList.toggle('f-busy', on); }
  function isBusy(form) { return form.dataset.busy === '1'; }
  function focusFirstError(form) { var el = $('[aria-invalid="true"]', form); if (el) el.focus(); }

  /* login */
  var lf = $('[data-form="login"]', dlg);
  lf.elements.miasto.addEventListener('change', function () { lf.elements.kino.value = ''; fillCinemas(lf.elements.miasto, lf.elements.kino, false); });
  lf.addEventListener('submit', function (e) {
    e.preventDefault(); if (isBusy(lf)) return; clearErrors(lf);
    var f = lf.elements;
    if (!f.miasto.value) fieldError(lf, 'miasto', 'Wybierz miasto.');
    if (!f.kino.value) fieldError(lf, 'kino', 'Wybierz kino.');
    if (!f.haslo.value) fieldError(lf, 'haslo', 'Wpisz hasło.');
    if ($('[aria-invalid]', lf)) { focusFirstError(lf); return; }
    busy(lf, true);
    call('logowanie', { miasto: f.miasto.value, kino: f.kino.value, haslo: f.haslo.value }).then(function (r) {
      busy(lf, false);
      if (!r.ok) { formError(lf, r.blad); f.haslo.select(); f.haslo.focus(); return; }
      f.haslo.value = ''; setUser(r); hide($('#e-moje-h')); window.scrollTo(0, 0);
    });
  });

  /* register */
  var rf = $('[data-form="register"]', dlg);
  function toggleOwn() {
    var cityOwn = rf.elements.miasto.value === '__inne', own = cityOwn || rf.elements.kino.value === '__inne';
    $('.f-own-city', rf).hidden = !cityOwn;
    $('.f-own', rf).hidden = !own;
    $('.f-cin', rf).hidden = cityOwn;
  }
  rf.elements.miasto.addEventListener('change', function () { rf.elements.kino.value = ''; fillCinemas(rf.elements.miasto, rf.elements.kino, true); toggleOwn(); });
  rf.elements.kino.addEventListener('change', function () { toggleOwn(); if (rf.elements.kino.value === '__inne') rf.elements.kino_wlasne.focus(); });
  rf.addEventListener('submit', function (e) {
    e.preventDefault(); if (isBusy(rf)) return; clearErrors(rf);
    var f = rf.elements, cityOwn = f.miasto.value === '__inne', own = cityOwn || f.kino.value === '__inne';
    if (!f.miasto.value) fieldError(rf, 'miasto', 'Wybierz miasto.');
    if (cityOwn && f.miasto_wlasne.value.trim().length < 3) fieldError(rf, 'miasto_wlasne', 'Wpisz nazwę miejscowości.');
    if (!cityOwn && f.miasto.value && !f.kino.value) fieldError(rf, 'kino', 'Wybierz kino albo zaznacz, że nie ma go na liście.');
    if (own && f.kino_wlasne.value.trim().length < 3) fieldError(rf, 'kino_wlasne', 'Wpisz nazwę kina.');
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(f.email.value.trim())) fieldError(rf, 'email', 'Sprawdź adres e-mail, np. kino@domena.pl.');
    if (f.haslo.value.length < 8) fieldError(rf, 'haslo', 'Hasło musi mieć co najmniej 8 znaków.');
    if (!f.regulamin.checked) fieldError(rf, 'regulamin', 'Zaakceptuj regulamin, żeby zgłosić kino.');
    if ($('[aria-invalid]', rf)) { focusFirstError(rf); return; }
    busy(rf, true);
    call('rejestracja', { miasto: f.miasto.value, miasto_wlasne: f.miasto_wlasne.value, kino: cityOwn ? '__inne' : f.kino.value, kino_wlasne: f.kino_wlasne.value, email: f.email.value, haslo: f.haslo.value, regulamin: f.regulamin.checked }).then(function (r) {
      busy(rf, false);
      if (!r.ok) {
        var fields = r.pola || {};
        Object.keys(fields).forEach(function (k) { fieldError(rf, k, fields[k]); });
        if (!Object.keys(fields).length || r.blad.indexOf('ma już konto') > -1) formError(rf, r.blad);
        if (Object.keys(fields).length) focusFirstError(rf); else $('[data-err="form"]', rf).focus();
        return;
      }
      f.haslo.value = '';
      var done = $('[data-form="done"]', dlg);
      $('.js-done-mail', done).textContent = (r.z_listy ? 'adres kina z listy M2 Films: ' : '') + r.email;
      var pl = $('.js-done-preview', done);
      if (r.link_podglad) { pl.hidden = false; $('a', pl).href = r.link_podglad; } else pl.hidden = true;
      show('done');
    });
  });
  $$('[data-reveal]').forEach(function (b) {
    b.addEventListener('click', function () { var i = b.parentNode.querySelector('input'); var t = i.type === 'password'; i.type = t ? 'text' : 'password'; b.textContent = t ? 'Ukryj' : 'Pokaż'; b.setAttribute('aria-pressed', t ? 'true' : 'false'); });
  });

  /* forgot */
  var ff = $('[data-form="forgot"]', dlg);
  ff.elements.miasto.addEventListener('change', function () { ff.elements.kino.value = ''; fillCinemas(ff.elements.miasto, ff.elements.kino, false); });
  ff.addEventListener('submit', function (e) {
    e.preventDefault(); if (isBusy(ff)) return; clearErrors(ff);
    var f = ff.elements;
    if (!f.miasto.value) fieldError(ff, 'miasto', 'Wybierz miasto.');
    if (!f.kino.value) fieldError(ff, 'kino', 'Wybierz kino.');
    if ($('[aria-invalid]', ff)) { focusFirstError(ff); return; }
    busy(ff, true);
    call('przypomnij', { miasto: f.miasto.value, kino: f.kino.value }).then(function (r) {
      busy(ff, false);
      if (r.ok) $('.f-ok', ff).textContent = r.info; else formError(ff, r.blad);
    });
  });

  document.addEventListener('click', function (e) { if (e.target.closest('[data-top]')) { e.preventDefault(); window.scrollTo({ top: 0, behavior: 'smooth' }); } });

  /* ---------- mobile menu: Escape and tap outside close it ---------- */
  function closeMenu() { var h = $('.gl header.gl-menu-open'); if (h) { h.classList.remove('gl-menu-open'); var b = $('.gl-nav__menu', h); b.setAttribute('aria-expanded', 'false'); b.setAttribute('aria-label', 'Otwórz menu'); } }
  $$('.gl-nav__menu').forEach(function (b) {
    b.setAttribute('aria-controls', 'f-nav');
    b.addEventListener('click', function () { setTimeout(function () { var open = b.getAttribute('aria-expanded') === 'true'; b.setAttribute('aria-label', open ? 'Zamknij menu' : 'Otwórz menu'); }, 0); });
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && dlg.hidden) closeMenu(); });
  document.addEventListener('click', function (e) { if (!e.target.closest('header')) closeMenu(); });

  /* ---------- city ribbon: stops on hover (CSS) and on tap ---------- */
  document.querySelectorAll('.f-ribbon').forEach(function (r) { r.addEventListener('click', function () { r.classList.toggle('is-paused'); }); });

  /* ---------- logged-in state ---------- */
  function setUser(r) {
    user = r && r.konto ? r : null;
    root.classList.toggle('is-in', !!user);
    if (!user) return;
    var k = user.konto, p = user.panel;
    $$('.js-cinema').forEach(function (n) { n.textContent = k.kino; });
    $$('.js-city-group').forEach(function (n) { n.textContent = k.miasto + ' · grupa ' + k.grupa; });
    renderPanel(p);
    var c = $('#c-city'), s = $('#c-cinema');   // the checker shows the logged-in cinema
    if (c && s) {
      if (!c.querySelector('option[value="' + CSS.escape(k.miasto) + '"]')) { var o = document.createElement('option'); o.value = k.miasto; o.textContent = k.miasto; c.appendChild(o); }
      c.value = k.miasto; c.dispatchEvent(new Event('change'));
      s.value = k.spoza_listy ? '__inne' : k.kino; s.dispatchEvent(new Event('change'));
    }
  }
  function renderPanel(p) {
    var card = $('#f-panel-card'); if (!card) return;
    var head = '<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><div><strong class="gl-d" style="font-size:20px">' + esc(user.konto.kino) + '</strong><div class="gl-muted" style="font-size:14px">' + esc(user.konto.miasto) + ' · grupa ' + p.grupa + '</div></div>';
    if (!p.dane) {
      card.innerHTML = head + '</div><div class="f-tile"><div class="gl-d f-tv">Pierwsze wyniki w pierwszy poniedziałek konkursu</div><div class="f-ts">Liczymy wszystkie seanse „Piesiula” od 1 stycznia. Próg Twojej grupy: ' + p.prog + ' widzów, minimum ' + seansow(p.min_seanse) + '.</div></div>';
      return;
    }
    var d = new Date(p.aktualizacja), when = d.toLocaleDateString('pl-PL', { weekday: 'long', day: 'numeric', month: 'long' }) + ', ' + d.toLocaleTimeString('pl-PL', { hour: '2-digit', minute: '2-digit' });
    var q = p.zakwalifikowane, lead = q && p.pozycja === 1;
    var badge = q ? '<span class="gl-badge gl-badge--ok">✓ Próg osiągnięty</span>' : '<span class="gl-badge f-badge-warn">Poniżej progu</span>';
    var miss = [];
    if (p.do_progu_widzow) miss.push(widzow(p.do_progu_widzow));
    if (p.brak_seansow) miss.push(seansow(p.brak_seansow));
    var tiles =
      '<div class="f-tile f-tile--hot' + (q ? ' f-tile--ok' : '') + '"><div class="f-tl">Wzrost</div><div class="gl-d f-tv">' + pct(p.wynik) + '</div><div class="f-ts">' + seansow(p.seanse) + '</div></div>' +
      '<div class="f-tile"><div class="f-tl">Pozycja</div><div class="gl-d f-tv">' + (q ? p.pozycja + '.' : '–') + '</div><div class="f-ts">' + (q ? 'na ' + p.w_rankingu + ' w&nbsp;grupie&nbsp;' + p.grupa : 'w rankingu po przekroczeniu progu') + '</div></div>' +
      (q ? '<div class="f-tile"><div class="f-tl">Do lidera</div><div class="gl-d f-tv f-tv--word">' + (lead ? '1. miejsce' : widzow(p.do_lidera_widzow)) + '</div><div class="f-ts">' + (lead ? 'prowadzisz w grupie' : 'lider: ' + pct(p.lider)) + '</div></div>'
         : '<div class="f-tile"><div class="f-tl">Do progu brakuje</div><div class="gl-d f-tv f-tv--word">' + miss.join(' i ') + '</div><div class="f-ts">próg grupy: ' + p.prog + ' widzów, min. ' + seansow(p.min_seanse) + '</div></div>');
    var bar = '';
    if (q && p.lider > 0) {
      var w = Math.max(4, Math.min(100, p.wynik / p.lider * 100));
      bar = '<div style="display:flex;flex-direction:column;gap:8px"><div class="gl-bar' + (q ? ' f-bar-ok' : '') + '" role="img" aria-label="Twój wynik ' + pct(p.wynik) + ', lider ' + pct(p.lider) + '"><i style="width:' + w.toFixed(1) + '%"></i></div><div class="gl-muted" style="display:flex;justify-content:space-between;font-size:13px"><span>Ty: ' + pct(p.wynik) + '</span><span>Lider: ' + pct(p.lider) + '</span></div></div>';
    }
    card.innerHTML = head + badge + '</div><div class="f-tiles">' + tiles + '</div>' + bar +
      '<span class="gl-muted" style="font-size:12px">Ostatnia aktualizacja: ' + esc(when) + (p.przykladowe ? ' · dane przykładowe' : '') + '</span>';
  }

  /* individual link from the e-mail to cinemas: ?kino=CODE preselects the city and cinema in the form */
  var q = ''; try { q = window.top.location.search; } catch (e) { q = location.search; }
  var kod = (q.match(/[?&]kino=([a-z2-7]{6})(?:&|$)/i) || [])[1];
  var zapro = kod && (window.KINA_KODY || {})[kod.toLowerCase()];
  call('me').then(function (r) {
    if (r.ok && r.zalogowane) { setUser(r); return; }
    if (!zapro || !KINA[zapro[0]]) return;
    rf.elements.miasto.value = zapro[0]; fillCinemas(rf.elements.miasto, rf.elements.kino, true);
    rf.elements.kino.value = zapro[1]; toggleOwn();
    var bar = document.createElement('div');
    bar.className = 'f-invite'; bar.setAttribute('data-out', '');
    bar.innerHTML = '<span>Zaproszenie do konkursu dla: <strong>' + esc(zapro[1]) + ' (' + esc(zapro[0]) + ')</strong></span><a href="#" class="gl-btn gl-btn--sm" data-register>Zgłoś kino</a>';
    var h = $('.gl header'); if (h) h.parentNode.insertBefore(bar, h.nextSibling);
  });
})();
