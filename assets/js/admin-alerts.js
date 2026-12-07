/* assets/js/admin-alerts.js — অ্যাডমিনে নতুন অর্ডারের নোটিফিকেশন: ঘণ্টা, ব্যাজ, পপ-আপ, শব্দ, ট্যাব-শিরোনাম। admin/new_orders.php থেকে JSON পোল করে। */
(function () {
  var bells = document.querySelectorAll('.na-bell');
  var panel = document.getElementById('naPanel');
  if (!bells.length || !panel) return;

  var cfg = bells[0].dataset;
  var URL = cfg.url, CSRF = cfg.csrf, ORDERS = cfg.orders;
  var INTERVAL = Math.max(5000, parseInt(cfg.interval, 10) || 30000);
  var state = { count: parseInt(cfg.count, 10) || 0, latest: parseInt(cfg.latest, 10) || 0, items: [], stopped: false };
  var list = panel.querySelector('.na-list');
  var soundCb = panel.querySelector('.na-sound');
  var markBtn = panel.querySelector('.na-mark');
  var baseTitle = document.title;
  var ctx = null, anchor = null;

  function soundOn() { try { return localStorage.getItem('naSound') !== '0'; } catch (e) { return true; } }
  soundCb.checked = soundOn();
  soundCb.addEventListener('change', function () { try { localStorage.setItem('naSound', soundCb.checked ? '1' : '0'); } catch (e) {} if (soundCb.checked) beep(); });

  function audioCtx() {
    var A = window.AudioContext || window.webkitAudioContext;
    if (!A) return null;
    if (!ctx) { try { ctx = new A(); } catch (e) { return null; } }
    if (ctx.state === 'suspended') { try { ctx.resume(); } catch (e) {} }
    return ctx;
  }
  /* ব্রাউজার নীতি: শব্দ চালাতে পাতায় অন্তত একবার ক্লিক/কী-প্রেস দরকার */
  ['click', 'keydown', 'touchstart'].forEach(function (ev) { document.addEventListener(ev, function () { audioCtx(); }, { once: true }); });

  function beep() {
    if (!soundOn()) return;
    var c = audioCtx();
    if (!c || c.state !== 'running') return;
    [[880, 0], [1175, 0.17]].forEach(function (p) {
      var o = c.createOscillator(), g = c.createGain(), t = c.currentTime + p[1];
      o.type = 'sine'; o.frequency.value = p[0];
      g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.25, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.3);
      o.connect(g); g.connect(c.destination); o.start(t); o.stop(t + 0.32);
    });
  }

  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function badgeText(n) { return n > 99 ? '99+' : String(n); }

  function setNavBadge(host, n, beforeSel) {
    if (!host) return;
    var em = host.querySelector('.nav-badge');
    if (n > 0) {
      if (!em) {
        em = document.createElement('em'); em.className = 'nav-badge'; em.title = 'নতুন';
        var ref = beforeSel ? host.querySelector(beforeSel) : null;
        if (ref) host.insertBefore(em, ref); else host.appendChild(em);
      }
      em.setAttribute('data-count', badgeText(n));
    } else if (em) { em.remove(); }
  }

  function render() {
    bells.forEach(function (b) {
      var c = b.querySelector('.na-count');
      if (!c) return;
      c.textContent = badgeText(state.count);
      c.hidden = state.count <= 0;
      b.setAttribute('aria-label', state.count > 0 ? 'নতুন অর্ডার ' + state.count + 'টি' : 'নতুন অর্ডার নেই');
    });
    document.title = (state.count > 0 ? '(' + state.count + ') ' : '') + baseTitle;
    setNavBadge(document.querySelector('#adminNav a[href$="/admin/orders.php"]'), state.count);
    setNavBadge(document.querySelector('#adminNav .nav-group[data-group="sales"] .nav-group-toggle'), state.count, '.ng-caret');
    markBtn.disabled = state.count <= 0;
    if (!state.items.length) {
      list.innerHTML = '<div class="na-empty">নতুন অর্ডার নেই।</div>';
    } else {
      list.innerHTML = state.items.map(function (i) {
        return '<a class="na-item" href="' + esc(i.url) + '"><span class="na-line"><b>' + esc(i.code) + '</b><span class="na-total">' + esc(i.total) + '</span></span>' +
               '<span class="na-sub">' + esc(i.name) + ' · ' + esc(i.at) + '</span></a>';
      }).join('') + (state.count > state.items.length ? '<div class="na-empty">আরও ' + (state.count - state.items.length) + 'টি নতুন অর্ডার আছে।</div>' : '');
    }
  }

  var toastEl = null, toastTimer = null;
  function toast(items) {
    if (!toastEl) { toastEl = document.createElement('div'); toastEl.className = 'na-toast'; toastEl.setAttribute('role', 'status'); document.body.appendChild(toastEl); }
    var one = items.length === 1 ? items[0] : null;
    toastEl.innerHTML = '<i class="fa-solid fa-bell"></i><div><b>' + (one ? 'নতুন অর্ডার ' + esc(one.code) : items.length + 'টি নতুন অর্ডার') + '</b>' +
      (one ? '<div class="na-sub">' + esc(one.name) + ' · ' + esc(one.total) + '</div>' : '') +
      '<a href="' + esc(one ? one.url : ORDERS) + '">' + (one ? 'অর্ডার খুলুন' : 'অর্ডার তালিকা') + '</a></div><button type="button" aria-label="বন্ধ করুন">&times;</button>';
    toastEl.classList.add('show');
    toastEl.querySelector('button').onclick = function () { toastEl.classList.remove('show'); };
    clearTimeout(toastTimer); toastTimer = setTimeout(function () { toastEl.classList.remove('show'); }, 9000);
  }

  function poll() {
    if (state.stopped) return Promise.resolve();
    return fetch(URL, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (r.status === 401 || r.status === 403) { state.stopped = true; return null; } return r.json(); })
      .then(function (j) {
        if (!j || !j.ok) return;
        var fresh = state.latest > 0 && j.latest_id > state.latest;
        var newItems = fresh ? j.items.filter(function (i) { return i.id > state.latest; }) : [];
        state.count = j.count; state.items = j.items; if (j.latest_id > state.latest) state.latest = j.latest_id;
        render();
        if (newItems.length) { toast(newItems); beep(); }
      })
      .catch(function () {});
  }

  function place(b) {
    var r = b.getBoundingClientRect(), w = Math.min(360, window.innerWidth - 24);
    panel.style.top = Math.round(r.bottom + 8) + 'px';
    panel.style.left = Math.round(Math.max(12, Math.min(r.left, window.innerWidth - w - 12))) + 'px';
  }
  function open(b) { anchor = b; place(b); panel.classList.add('show'); bells.forEach(function (x) { x.setAttribute('aria-expanded', 'true'); }); poll(); }
  function close() { panel.classList.remove('show'); anchor = null; bells.forEach(function (x) { x.setAttribute('aria-expanded', 'false'); }); }

  bells.forEach(function (b) { b.addEventListener('click', function (e) { e.stopPropagation(); if (panel.classList.contains('show') && anchor === b) close(); else open(b); }); });
  document.addEventListener('click', function (e) { if (panel.classList.contains('show') && !panel.contains(e.target)) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
  window.addEventListener('resize', function () { if (anchor) place(anchor); });

  markBtn.addEventListener('click', function () {
    markBtn.disabled = true;
    var fd = new URLSearchParams(); fd.set('csrf', CSRF); fd.set('action', 'mark_all');
    fetch(URL, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: fd.toString() })
      .then(function () { return poll(); });
  });

  setInterval(function () { if (document.visibilityState === 'visible') poll(); }, INTERVAL);
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') poll(); });
  window.AdminAlerts = { poll: poll, state: state, beep: beep };
  render();
})();
