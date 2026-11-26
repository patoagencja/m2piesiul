/* GRAJ Z M2 FILMS · makiety strony głównej · skrypt wspólny (bez zależności) */
(function () {
  var GROUPS = {
    A: { range: 'do 100 widzów na film', prog: 54, count: 197, tone: '#FFE9DC' },
    B: { range: '101–200 widzów na film', prog: 143, count: 118, tone: '#D4EEE3' },
    C: { range: '201–300 widzów na film', prog: 246, count: 43, tone: '#D9E9FB' },
    D: { range: 'powyżej 300 widzów na film', prog: 389, count: 28, tone: '#FFF0B8' }
  };
  var ARROW = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" style="stroke-width:2.5;stroke-linecap:round;stroke-linejoin:round;flex:none" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  /* --- sprawdzarka grupy --- */
  var city = document.querySelector('#c-city, #b-city');
  var cinema = document.querySelector('#c-cinema, #b-cinema');
  if (city && cinema && window.KINA) {
    var box = city.closest('section, #sprawdz').querySelector('[aria-live="polite"]');
    var placeholder = box ? box.innerHTML : '';
    var baseBg = box ? box.style.background : '';
    city.addEventListener('change', function () {
      var list = window.KINA[city.value] || [];
      var html = '<option value="">' + (city.value ? 'Wybierz kino' : 'Najpierw wybierz miasto') + '</option>';
      list.forEach(function (k) { html += '<option value="' + esc(k[0]) + '">' + esc(k[0]) + '</option>'; });
      html += '<option value="__inne">Nie ma mojego kina na liście</option>';
      cinema.innerHTML = html;
      cinema.disabled = !city.value;
      reset();
    });
    cinema.addEventListener('change', function () {
      if (!cinema.value) return reset();
      var other = cinema.value === '__inne';
      var hit = (window.KINA[city.value] || []).filter(function (k) { return k[0] === cinema.value; })[0];
      var g = other ? 'A' : (hit ? hit[1] : 'A');
      var G = GROUPS[g];
      box.style.background = G.tone;
      box.innerHTML =
        '<div class="gl-pop" style="display:flex;flex-direction:column;gap:10px">' +
        '<span style="font-weight:600;color:#3D3631">' + (other ? 'Kino spoza listy' : esc(cinema.value) + ' · ' + esc(city.value)) + '</span>' +
        '<div style="display:flex;align-items:baseline;gap:12px"><span class="gl-d" style="font-size:104px;line-height:.85">' + g + '</span><span style="font-weight:700;font-size:18px;color:#1C1917">grupa</span></div>' +
        '<dl style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:4px 0 0">' +
        '<div style="background:rgba(255,255,255,.7);border-radius:14px;padding:12px 14px"><dt style="font-size:13px;color:#57534E">Próg grupy</dt><dd class="gl-d" style="margin:2px 0 0;font-size:22px">' + G.prog + ' widzów</dd></div>' +
        '<div style="background:rgba(255,255,255,.7);border-radius:14px;padding:12px 14px"><dt style="font-size:13px;color:#57534E">Kin w grupie</dt><dd class="gl-d" style="margin:2px 0 0;font-size:22px">' + G.count + '</dd></div></dl>' +
        '<p style="font-size:15px;color:#44403C">Historycznie ' + G.range + '. Przekrocz próg i miej największy wzrost w grupie.</p>' +
        '<a class="gl-btn gl-btn--dark gl-btn--sm" href="#" data-todo style="align-self:flex-start;margin-top:6px">Zgłoś to kino ' + ARROW + '</a></div>';
    });
    function reset() { if (box) { box.innerHTML = placeholder; box.style.background = baseBg; } }
  }

  /* --- licznik dni --- */
  var cv = document.getElementById('cd-value');
  if (cv) {
    var DAY = 864e5, now = Date.now();
    var reg = Date.UTC(2026, 10, 29, 23, 0), start = Date.UTC(2026, 11, 31, 23, 0), end = Date.UTC(2027, 1, 28, 23, 0);
    var label, val;
    if (now < reg) { label = 'Do startu rejestracji'; val = Math.ceil((reg - now) / DAY); }
    else if (now < start) { label = 'Do startu konkursu'; val = Math.ceil((start - now) / DAY); }
    else if (now < end) { label = 'Do końca konkursu'; val = Math.ceil((end - now) / DAY); }
    else { label = 'Konkurs zakończony'; val = 0; }
    cv.textContent = val;
    document.getElementById('cd-days').textContent = val === 1 ? 'dzień' : 'dni';
    document.getElementById('cd-label').textContent = label;
  }

  /* --- menu mobilne --- */
  document.querySelectorAll('.gl-nav__menu').forEach(function (btn) {
    var header = btn.closest('header');
    header.style.position = 'relative';
    btn.setAttribute('aria-expanded', 'false');
    btn.addEventListener('click', function () {
      var open = header.classList.toggle('gl-menu-open');
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    header.querySelectorAll('.gl-nav__links a').forEach(function (a) {
      a.addEventListener('click', function () { header.classList.remove('gl-menu-open'); btn.setAttribute('aria-expanded', 'false'); });
    });
  });

  /* --- linki do kolejnych ekranów (makieta) --- */
  var toast = document.createElement('div');
  toast.className = 'mk-toast'; toast.setAttribute('role', 'status');
  document.body.appendChild(toast);
  var t;
  document.addEventListener('click', function (e) {
    var a = e.target.closest('a[data-todo]');
    if (!a) return;
    e.preventDefault();
    toast.textContent = 'Ten ekran pokażemy w kolejnym etapie projektu.';
    toast.classList.add('mk-toast--on');
    clearTimeout(t); t = setTimeout(function () { toast.classList.remove('mk-toast--on'); }, 2600);
  });
})();
