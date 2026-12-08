/* Loan Bridge - small, dependency-free UI helpers (works fully offline). */
(function () {
  'use strict';

  // ---- sortable + filterable tables
  document.querySelectorAll('table.datatable').forEach(function (t) {
    var tbody = t.tBodies[0];
    if (!tbody) return;
    var rows = tbody.querySelectorAll('tr');
    // pagination: long tables show a page at a time (25 / 50 / 100 / all), keeping filter and sort working across pages
    var dataRows = function () { return Array.prototype.filter.call(tbody.rows, function (r) { return r.cells.length > 1; }); };
    t._size = 25; t._page = 0;
    var pager = null;
    t._refresh = function () {
      var all = dataRows(), vis = all.filter(function (r) { return !r.dataset.f; }), size = t._size;
      if (!size) { all.forEach(function (r) { r.style.display = r.dataset.f ? 'none' : ''; }); }
      else {
        var pages = Math.max(1, Math.ceil(vis.length / size));
        if (t._page >= pages) t._page = pages - 1;
        all.forEach(function (r) { r.style.display = 'none'; });
        vis.slice(t._page * size, (t._page + 1) * size).forEach(function (r) { r.style.display = ''; });
      }
      if (!pager) return;
      var from = size ? t._page * size + 1 : 1, to = size ? Math.min(vis.length, (t._page + 1) * size) : vis.length;
      pager.querySelector('.pg-info').textContent = vis.length ? 'Showing ' + from + '–' + to + ' of ' + vis.length : 'No matching rows';
      pager.querySelector('.pg-prev').disabled = !size || t._page === 0;
      pager.querySelector('.pg-next').disabled = !size || to >= vis.length;
    };
    if (dataRows().length > 25) {
      pager = document.createElement('div');
      pager.className = 'pager';
      pager.innerHTML = '<span class="pg-info"></span><span class="pg-ctl"><button type="button" class="btn sm pg-prev">&lsaquo; Previous</button> <button type="button" class="btn sm pg-next">Next &rsaquo;</button> ' +
        '<select class="pg-size" aria-label="Rows per page"><option value="25">25 per page</option><option value="50">50 per page</option><option value="100">100 per page</option><option value="0">All rows</option></select></span>';
      t.closest('.tbl-wrap').after(pager);
      pager.querySelector('.pg-prev').addEventListener('click', function () { t._page--; t._refresh(); });
      pager.querySelector('.pg-next').addEventListener('click', function () { t._page++; t._refresh(); });
      pager.querySelector('.pg-size').addEventListener('change', function (e) { t._size = parseInt(e.target.value, 10); t._page = 0; t._refresh(); });
      t._refresh();
    }
    if (rows.length > 8 && !t.classList.contains('nofilter')) {
      var tools = document.createElement('div');
      tools.className = 'tbl-tools';
      tools.innerHTML = '<input type="search" placeholder="Filter this table…" aria-label="Filter table">';
      t.closest('.tbl-wrap').before(tools);
      tools.firstChild.addEventListener('input', function (e) {
        var q = e.target.value.toLowerCase();
        tbody.querySelectorAll('tr').forEach(function (r) { if (r.textContent.toLowerCase().indexOf(q) > -1) delete r.dataset.f; else r.dataset.f = '1'; });
        t._page = 0; t._refresh();
      });
    }
    t.tHead.querySelectorAll('th').forEach(function (th, i) {
      th.addEventListener('click', function () {
        var dir = th.classList.contains('asc') ? -1 : 1;
        t.tHead.querySelectorAll('th').forEach(function (x) { x.classList.remove('asc', 'desc'); });
        th.classList.add(dir === 1 ? 'asc' : 'desc');
        var arr = Array.prototype.slice.call(tbody.querySelectorAll('tr')).filter(function (r) { return r.cells.length > 1; });
        arr.sort(function (a, b) {
          var ca = a.cells[i], cb = b.cells[i];
          var va = ca.dataset.v !== undefined ? parseFloat(ca.dataset.v) : ca.textContent.trim().toLowerCase();
          var vb = cb.dataset.v !== undefined ? parseFloat(cb.dataset.v) : cb.textContent.trim().toLowerCase();
          return (va > vb ? 1 : va < vb ? -1 : 0) * dir;
        });
        arr.forEach(function (r) { tbody.appendChild(r); });
        if (t._refresh) t._refresh();
      });
    });
  });

  // ---- thousands separators on money inputs
  function fmt(el) {
    var d = el.value.replace(/[^\d]/g, '');
    el.value = d ? Number(d).toLocaleString('en-US') : '';
  }
  document.querySelectorAll('input.money').forEach(function (el) {
    el.addEventListener('input', function () { fmt(el); el.dispatchEvent(new Event('moneychange', { bubbles: true })); });
    el.addEventListener('focus', function () { el.select(); });
  });

  // ---- confirmation dialogs
  document.addEventListener('submit', function (e) {
    var m = e.target.getAttribute('data-confirm') || (e.submitter && e.submitter.getAttribute('data-confirm'));
    if (m && !window.confirm(m)) e.preventDefault();
  });
  document.addEventListener('click', function (e) {
    var a = e.target.closest('a[data-confirm]');
    if (a && !window.confirm(a.getAttribute('data-confirm'))) e.preventDefault();
    var p = e.target.closest('[data-print]');
    if (p) { e.preventDefault(); window.print(); }
  });

  // ---- connectivity: never let the user believe an unconfirmed transaction was saved
  var banner = null;
  var showOffline = function (on) {
    if (on && !banner) {
      banner = document.createElement('div');
      banner.className = 'flash error';
      banner.style.cssText = 'position:sticky;top:0;z-index:50;margin:0';
      banner.textContent = 'You are offline. Nothing can be saved until the connection returns — do not assume a transaction was recorded unless you saw its confirmation.';
      document.body.insertBefore(banner, document.body.firstChild);
    } else if (!on && banner) { banner.remove(); banner = null; }
  };
  window.addEventListener('offline', function () { showOffline(true); });
  window.addEventListener('online', function () { showOffline(false); });
  if (navigator.onLine === false) showOffline(true);
  document.addEventListener('submit', function (e) {
    if (navigator.onLine === false) {
      e.preventDefault();
      window.alert('You are offline, so this was NOT saved. Reconnect and submit again.');
    }
  }, true);

  // ---- prevent double submission
  document.addEventListener('submit', function (e) {
    if (e.defaultPrevented) return;
    var f = e.target;
    if (f.method && f.method.toLowerCase() === 'post') {
      var b = f.querySelectorAll('button[type=submit]');
      setTimeout(function () { b.forEach(function (x) { x.disabled = true; }); }, 0);
      setTimeout(function () { b.forEach(function (x) { x.disabled = false; }); }, 8000);
    }
  });

  // ---- live loan calculator (mirrors app/services/calc.php: half-up rounding on basis points)
  var calc = document.getElementById('live-calc');
  if (calc) {
    var num = function (id) { var el = document.getElementById(id); return el ? (parseFloat(String(el.value).replace(/,/g, '')) || 0) : 0; };
    var pct = function (amt, p) { return Math.floor(amt * Math.round(p * 100) / 10000 + 0.5); };
    var run = function () {
      var P = num('f_approved_principal'), months = Math.max(1, num('f_months'));
      var interest = pct(P, num('f_rate_pct')) * months;
      var proc = pct(P, num('f_processing_pct'));
      var app = num('f_application_fee'), insp = num('f_inspection_fee'), other = num('f_other_fees');
      var fees = proc + app + insp + other;
      var ded = document.getElementById('f_fees_deducted').checked;
      var net = ded ? P - fees : P;
      var f = function (n) { return Number(n).toLocaleString('en-US'); };
      calc.innerHTML = '<table>' +
        '<tr><td>Approved principal</td><td>' + f(P) + '</td></tr>' +
        '<tr><td>Interest (' + num('f_rate_pct') + '% × ' + months + ' month' + (months > 1 ? 's' : '') + ', flat)</td><td>' + f(interest) + '</td></tr>' +
        '<tr class="tot"><td>Principal + interest</td><td>' + f(P + interest) + '</td></tr>' +
        '<tr><td>Processing fee (' + num('f_processing_pct') + '%)</td><td>' + f(proc) + '</td></tr>' +
        '<tr><td>Application fee</td><td>' + f(app) + '</td></tr>' +
        '<tr><td>Inspection fee</td><td>' + f(insp) + '</td></tr>' +
        (other ? '<tr><td>Other deductions</td><td>' + f(other) + '</td></tr>' : '') +
        '<tr class="tot"><td>Total fees</td><td>' + f(fees) + '</td></tr>' +
        '<tr class="tot"><td>' + (ded ? 'Net disbursement (fees deducted)' : 'Net disbursement (fees paid separately)') + '</td><td>' + f(net) + '</td></tr>' +
        '<tr><td>Total contractual amount due</td><td>' + f(P + interest + (ded ? 0 : fees)) + '</td></tr></table>';
    };
    document.querySelectorAll('#approve-form input, #approve-form select').forEach(function (el) { el.addEventListener('input', run); el.addEventListener('change', run); el.addEventListener('moneychange', run); });
    run();
  }

  // ---- payment preview (allocation shown before posting)
  var pay = document.querySelector('input[data-due]');   // the field's own id wins over a second id attribute, so find it by its data
  if (pay) {
    var allocBox = document.getElementById('pay-alloc'), alloc = null;
    try { alloc = JSON.parse(pay.dataset.alloc || 'null'); } catch (e) { alloc = null; }
    var names = { penalty: 'Penalty', fee: 'Fees', interest: 'Interest', principal: 'Principal' };
    function showAlloc(v) {
      if (!allocBox || !alloc) return;
      var left = v, parts = [];
      alloc.order.forEach(function (c) { var take = Math.min(left, alloc.bal[c] || 0); if (take > 0) { parts.push(names[c] + ' ' + take.toLocaleString('en-US')); left -= take; } });
      allocBox.textContent = v > 0 && parts.length ? 'This payment will clear, in order: ' + parts.join(' \u2192 ') + (left > 0 ? ' \u00b7 excess ' + left.toLocaleString('en-US') : '') : '';
    }
    document.addEventListener('click', function (e) {
      var b = e.target.closest ? e.target.closest('[data-fill]') : null;
      if (!b) return;
      pay.value = Number(b.getAttribute('data-fill')).toLocaleString('en-US');
      pay.dispatchEvent(new Event('input', { bubbles: true }));
    });
    pay.addEventListener('input', function () {
      var due = parseFloat(pay.dataset.due || '0');
      var v = parseFloat(pay.value.replace(/,/g, '')) || 0;
      var note = document.getElementById('pay-note');
      showAlloc(v);
      if (!note) return;
      if (v > due) { note.textContent = 'Exceeds outstanding by ' + (v - due).toLocaleString('en-US') + ' — tick “record excess as customer credit” (requires authorization) or reduce the amount.'; note.style.color = 'var(--bad)'; }
      else if (v === due && v > 0) { note.textContent = 'Full settlement — the loan will close automatically.'; note.style.color = 'var(--ok)'; }
      else { note.textContent = v > 0 ? 'Balance after payment: ' + (due - v).toLocaleString('en-US') : ''; note.style.color = ''; }
    });
  }

  // ---- organisation code follows the organisation name while typing (until edited by hand)
  var slugSrc = document.querySelector('[data-slug-source]'), slugDst = document.querySelector('[data-slug-target]');
  if (slugSrc && slugDst) {
    var touched = false;
    slugDst.addEventListener('input', function () { touched = true; });
    slugSrc.addEventListener('input', function () { if (!touched) slugDst.value = slugSrc.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 24); });
  }

  // ---- Report Centre: filter the list by category and by words
  var rs = document.querySelector('[data-report-search]'), catSel = '';
  function filterReports() {
    var q = rs ? rs.value.trim().toLowerCase() : '', any = false;
    var useCat = q ? '' : catSel;
    document.querySelectorAll('[data-report-cat]').forEach(function (cat) {
      var n = 0, inCat = !useCat || cat.getAttribute('data-cat') === useCat;
      cat.querySelectorAll('[data-report-item]').forEach(function (it) { var m = inCat && (!q || it.getAttribute('data-text').indexOf(q) !== -1); it.hidden = !m; if (m) n++; });
      cat.hidden = n === 0; if (n) any = true;
    });
    var none = document.querySelector('[data-report-none]'); if (none) none.hidden = any;
  }
  var onBtn = document.querySelector('[data-cat-filter].on'); if (onBtn) catSel = onBtn.getAttribute('data-cat-filter');
  if (rs) rs.addEventListener('input', filterReports);
  document.querySelectorAll('[data-cat-filter]').forEach(function (b) {
    b.addEventListener('click', function () {
      catSel = b.getAttribute('data-cat-filter');
      document.querySelectorAll('[data-cat-filter]').forEach(function (x) { x.classList.toggle('on', x === b); });
      filterReports();
    });
  });

  // ---- sign-in page: "Sign in to a different organisation" reveals the organisation code field
  document.querySelectorAll('[data-org-toggle]').forEach(function (b) {
    b.addEventListener('click', function () {
      var box = document.getElementById('org-field'), inp = document.getElementById('lf-org');
      if (!box || !inp) return;
      box.hidden = false; inp.disabled = false; inp.value = ''; b.parentNode.hidden = true; inp.focus();
    });
  });

  // ---- sign-in page: the list of organisation codes; tapping one fills the code box
  document.querySelectorAll('[data-org-list]').forEach(function (b) {
    b.addEventListener('click', function () { var l = document.getElementById('org-list'); if (l) l.hidden = !l.hidden; });
  });
  document.querySelectorAll('[data-org-pick]').forEach(function (b) {
    b.addEventListener('click', function () {
      var box = document.getElementById('org-field'), inp = document.getElementById('lf-org');
      if (!box || !inp) return;
      box.hidden = false; inp.disabled = false; inp.value = b.getAttribute('data-org-pick');
      var sw = document.querySelector('[data-org-toggle]'); if (sw) sw.parentNode.hidden = true;
      document.getElementById('org-list').hidden = true; document.getElementById('lf-user').focus();
    });
  });

  // ---- copy buttons (organisation code and similar)
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var text = b.getAttribute('data-copy'), done = function () { var o = b.innerHTML; b.textContent = 'Copied'; setTimeout(function () { b.innerHTML = o; }, 1500); };
      if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, function () {}); return; }
      var t = document.createElement('textarea'); t.value = text; t.style.position = 'fixed'; t.style.opacity = '0'; document.body.appendChild(t); t.select();
      try { document.execCommand('copy'); done(); } catch (e) {} document.body.removeChild(t);
    });
  });

  // ---- phones: bring the current tab into view in a scrolling tab strip
  document.querySelectorAll('.tabs').forEach(function (t) {
    var on = t.querySelector('a.on');
    if (on && t.scrollWidth > t.clientWidth) t.scrollLeft = Math.max(0, on.offsetLeft - 24);
  });

  // ---- show / hide the password on the sign-in page
  document.querySelectorAll('[data-toggle-pw]').forEach(function (b) {
    b.addEventListener('click', function () { var i = b.parentNode.querySelector('input'); if (i) i.type = i.type === 'password' ? 'text' : 'password'; });
  });

  // ---- photograph capture: choose a file or use the device camera
  document.querySelectorAll('[data-photo]').forEach(function (box) {
    var input = box.querySelector('[data-photo-file]'), prev = box.querySelector('.photo-prev'), cam = box.querySelector('.cam'),
        video = box.querySelector('video'), msg = box.querySelector('.photo-msg'), stream = null;
    function show(file) {
      var url = URL.createObjectURL(file);
      if (prev.tagName === 'IMG') prev.src = url;
      else { var img = document.createElement('img'); img.className = 'photo-prev'; img.src = url; img.alt = ''; prev.replaceWith(img); prev = img; }
    }
    function stop() { if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; } cam.hidden = true; }
    input.addEventListener('change', function () { if (input.files[0]) show(input.files[0]); });
    box.querySelector('[data-photo-cam]').addEventListener('click', function () {
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { msg.textContent = 'The camera needs HTTPS (or localhost) and a supported browser. Use Choose file instead.'; return; }
      navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 960 } }, audio: false }).then(function (s) {
        stream = s; video.srcObject = s; video.play(); cam.hidden = false;
      }).catch(function () { msg.textContent = 'Camera access was blocked or no camera was found. Use Choose file instead.'; });
    });
    box.querySelector('[data-photo-cancel]').addEventListener('click', stop);
    box.querySelector('[data-photo-snap]').addEventListener('click', function () {
      var w = video.videoWidth || 640, h = video.videoHeight || 480, k = Math.min(1, 800 / Math.max(w, h)), c = document.createElement('canvas');
      c.width = Math.round(w * k); c.height = Math.round(h * k); c.getContext('2d').drawImage(video, 0, 0, c.width, c.height);
      c.toBlob(function (b) {
        if (!b) return;
        var f = new File([b], 'camera-' + Date.now() + '.jpg', { type: 'image/jpeg' }), dt = new DataTransfer();
        dt.items.add(f); input.files = dt.files; show(f); msg.textContent = 'Photo captured — it is saved when you submit the form.'; stop();
      }, 'image/jpeg', 0.86);
    });
  });

  // ---- CSP-safe behaviours driven by data attributes
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-nav-toggle]')) { var sd = document.getElementById('side'); if (sd) sd.classList.toggle('open'); }
    if (e.target.closest('[data-back]')) { e.preventDefault(); if (history.length > 1) history.back(); else window.close(); }
  });
  document.addEventListener('change', function (e) {
    var au = e.target.closest('[data-autosubmit]');
    if (au && au.form) au.form.submit();
    var g = e.target.closest('[data-goto]');
    if (g && g.value) window.location.href = g.getAttribute('data-goto').replace('{v}', encodeURIComponent(g.value));
    var c = e.target.closest('[data-check-values]');
    if (c) { var p = c.getAttribute('data-check-values').split('|'); c.value = c.checked ? p[0] : p[1]; }
  });
  document.querySelectorAll('form[data-sum-target]').forEach(function (f) {
    f.addEventListener('input', function (e) {
      if (!e.target.dataset.dn) return;
      var t = 0;
      f.querySelectorAll('[data-dn]').forEach(function (i) { t += (parseInt(i.value, 10) || 0) * parseInt(i.dataset.dn, 10); });
      var c = document.getElementById(f.getAttribute('data-sum-target'));
      if (c) c.value = t ? t.toLocaleString('en-US') : '';
    });
  });
  if (document.querySelector('[data-autoprint]')) window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });

  // ---- idle warning (server enforces the real timeout)
  var idleMs = parseInt(document.body.getAttribute('data-idle-ms') || '0', 10);
  if (idleMs) {
    var idle;
    var reset = function () {
      clearTimeout(idle);
      idle = setTimeout(function () { window.location.href = 'index.php?p=dashboard'; }, idleMs + 2000);
    };
    ['click', 'keydown', 'mousemove', 'scroll'].forEach(function (ev) { document.addEventListener(ev, reset, { passive: true }); });
    reset();
  }

  // ---- auto-dismiss success notices
  document.querySelectorAll('.flash.ok').forEach(function (f) { setTimeout(function () { f.style.display = 'none'; }, 9000); });
})();

/* Linked address drop-downs: district > county > sub-county > parish > village (names under the parent value; typing is always allowed). */
(function () {
  var box = document.querySelector('[data-geo]');
  if (!box) return;
  var base = box.getAttribute('data-geo'), order = ['district', 'county', 'subcounty', 'parish', 'village'], inp = {}, cache = {};
  order.forEach(function (k) { inp[k] = box.querySelector('[data-geo-level="' + k + '"]'); });
  function chain(upTo) { var q = ''; for (var i = 0; i < upTo; i++) q += '&' + order[i] + '=' + encodeURIComponent(inp[order[i]].value.trim()); return q; }
  function load(i) {
    var k = order[i], url = base + (base.indexOf('?') >= 0 ? '&' : '?') + 'level=' + k + chain(i);
    if (i > 0 && !inp[order[i - 1]].value.trim()) { inp[k].list.innerHTML = ''; return; }
    (cache[url] ? Promise.resolve(cache[url]) : fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) { cache[url] = d; return d; })).then(function (names) {
      var dl = inp[k].list; dl.innerHTML = ''; names.forEach(function (n) { var o = document.createElement('option'); o.value = n; dl.appendChild(o); });
    }).catch(function () {});
  }
  order.forEach(function (k, i) {
    inp[k].addEventListener('change', function () { for (var j = i + 1; j < order.length; j++) { inp[order[j]].value = ''; } for (var j2 = i + 1; j2 < order.length; j2++) load(j2); });
    inp[k].addEventListener('input', function () { if (i + 1 < order.length) load(i + 1); });
    inp[k].addEventListener('focus', function () { load(i); });
  });
  load(0); for (var i = 1; i < order.length; i++) load(i);
})();

/* Attach an existing client to a new loan application: search as you type. */
(function () {
  var box = document.querySelector('.client-pick[data-lookup]'), q = box && box.querySelector('[data-client-q]');
  if (!q) return;
  var res = box.querySelector('[data-client-results]'), t = null;
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; }
  q.addEventListener('input', function () {
    clearTimeout(t); var v = q.value.trim();
    if (v.length < 2) { res.hidden = true; return; }
    t = setTimeout(function () {
      fetch(box.getAttribute('data-lookup') + (box.getAttribute('data-lookup').indexOf('?') >= 0 ? '&' : '?') + 'q=' + encodeURIComponent(v), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (list) {
        res.hidden = false;
        res.innerHTML = list.length ? list.map(function (c) { return '<a href="' + esc(c.url) + '" class="client-hit' + (c.status !== 'Active' ? ' off' : '') + '"><b>' + esc(c.name) + '</b><span>' + esc(c.no) + ' &middot; ' + esc(c.phone) + ' &middot; ' + esc(c.branch) + ' &middot; ' + esc(c.status) + (c.kyc !== 'Verified' ? ' &middot; KYC ' + esc(c.kyc) : '') + '</span></a>'; }).join('') : '<div class="client-none">No client matches. Check the spelling or register the client first.</div>';
      });
    }, 200);
  });
})();

/* Phone menu: tapping outside, a link, or Escape closes the drawer. */
(function () {
  var side = document.getElementById('side'); if (!side) return;
  function close() { side.classList.remove('open'); document.body.classList.remove('nav-open'); }
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-nav-toggle]')) { setTimeout(function () { document.body.classList.toggle('nav-open', side.classList.contains('open')); }, 0); return; }
    if (e.target.closest('[data-nav-close]') || (side.classList.contains('open') && e.target.closest('#side a'))) close();
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();

/* Loan application form: live repayment-capacity preview (same arithmetic as the server) */
(function () {
  var f = document.querySelector('form[data-cap]');
  if (!f) return;
  var cfg = {}, out = f.querySelector('[data-cap-out]');
  try { cfg = JSON.parse(f.getAttribute('data-cap')); } catch (e) { return; }
  function num(v) { return parseInt(String(v || '').replace(/[^0-9-]/g, ''), 10) || 0; }
  function val(n) { var el = f.elements[n]; return el ? el.value : ''; }
  function fmt(n) { return Math.round(n).toLocaleString('en-US'); }
  function periods(m, fr) { return Math.max(1, fr === 'weekly' ? Math.round(m * 52 / 12) : (fr === 'daily' ? m * 30 : m)); }
  function interest(P, rate, m, fr, method, fixed) {
    if (method === 'fixed') return fixed || 0;
    if (method !== 'reducing' && method !== 'amortized') return Math.round(P * Math.round(rate * 100) / 10000) * m;
    var n = periods(m, fr), i = rate / 100 * (fr === 'weekly' ? 12 / 52 : (fr === 'daily' ? 12 / 365 : 1));
    var pay = Math.round(i > 0 ? P * i / (1 - Math.pow(1 + i, -n)) : P / n), share = Math.floor(P / n), bal = P, tot = 0;
    for (var k = 1; k <= n; k++) { var it = Math.round(bal * i), p = k === n ? bal : Math.min(bal, method === 'reducing' ? share : Math.max(0, pay - it)); tot += it; bal -= p; }
    return tot;
  }
  function render() {
    var P = num(val('amount_requested')), m = parseInt(val('period_months'), 10) || 1, fr = val('frequency') || 'monthly';
    if (!out) return;
    if (P <= 0) { out.innerHTML = '<div class="notice info">Enter the amount to see the total to repay and whether the client can afford it.</div>'; return; }
    var prod = (cfg.products || {})[val('product_id')], rate = parseFloat(val('proposed_rate_pct')) || (prod ? prod.rate : cfg.rate), method = prod ? prod.method : cfg.method;
    var it = interest(P, rate, m, fr, method, prod ? prod.fixed : 0), total = P + it, inst = Math.ceil(total / m);
    var inc = num(val('monthly_income')), exp = num(val('monthly_expenses')), sur = inc - exp, cover = inst > 0 ? sur / inst : 0;
    var verdict = inc <= 0 ? ['No income recorded', 'bad'] : (cover >= 1.5 ? ['Strong', 'ok'] : (cover >= 1 ? ['Adequate', 'ok'] : ['Insufficient', 'bad']));
    out.innerHTML = '<div class="card cap-card"><div class="card-h"><h3>Repayment capacity (estimate)</h3><span class="badge b-' + verdict[1] + '">' + verdict[0] + '</span></div>' +
      '<div class="cap-grid"><div><small>Rate</small><b>' + (method === 'fixed' ? 'fixed' : rate + '% a month') + ' · ' + ({reducing: 'reducing balance', amortized: 'amortized', fixed: 'fixed amount'}[method] || 'flat') + '</b></div>' +
      '<div><small>Interest</small><b>UGX ' + fmt(it) + '</b></div><div><small>Total to repay</small><b>UGX ' + fmt(total) + '</b></div>' +
      '<div><small>Monthly instalment</small><b>UGX ' + fmt(inst) + '</b></div><div><small>Monthly surplus</small><b>UGX ' + fmt(sur) + '</b></div>' +
      '<div><small>Surplus covers instalment</small><b>' + (inc > 0 ? cover.toFixed(2) + ' times' : '—') + '</b></div></div></div>';
  }
  f.addEventListener('input', render); f.addEventListener('change', render); render();
})();

/* Printing shows every row, not just the current page. */
(function () {
  var tbls = function () { return document.querySelectorAll('table.datatable'); };
  window.addEventListener('beforeprint', function () { tbls().forEach(function (t) { Array.prototype.forEach.call(t.tBodies[0].rows, function (r) { r.style.display = ''; }); }); });
  window.addEventListener('afterprint', function () { tbls().forEach(function (t) { if (t._refresh) t._refresh(); }); });
})();

/* ---- PWA install prompt: shown when the browser fires beforeinstallprompt */
document.addEventListener('click', function (e) {
  if (!e.target.closest('[data-install-app]') || !window._swInstall) return;
  window._swInstall.prompt();
  window._swInstall.userChoice.then(function () {
    window._swInstall = null;
    document.querySelectorAll('[data-install-app]').forEach(function (b) { b.hidden = true; });
  });
});

/* Press / anywhere (outside a field) to jump to the search box. */
document.addEventListener('keydown', function (e) {
  if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
  var t = e.target, tag = (t.tagName || '').toLowerCase();
  if (tag === 'input' || tag === 'textarea' || tag === 'select' || t.isContentEditable) return;
  var q = document.querySelector('.gsearch input[type=search]');
  if (q) { e.preventDefault(); q.focus(); q.select(); }
});

/* ---- phones: the dashboard folds into sections (the important ones open), long lists show five rows, the open state is remembered */
(function () {
  if (!window.matchMedia || !window.matchMedia('(max-width: 800px)').matches) return;
  var marks = document.querySelectorAll('.dash-mark');
  if (marks.length) {
    var KEY = 'bono-dash-open', saved = {};
    try { saved = JSON.parse(localStorage.getItem(KEY) || '{}'); } catch (e) {}
    marks.forEach(function (m) {
      var nodes = [], n = m.nextElementSibling;
      while (n && !n.classList.contains('dash-mark')) { nodes.push(n); n = n.nextElementSibling; }
      var real = nodes.filter(function (x) { return x.textContent.trim() !== '' || x.querySelector('svg, img, table'); });
      if (!real.length) { m.remove(); return; }
      var t = m.getAttribute('data-t'), d = document.createElement('details'), s = document.createElement('summary');
      d.className = 'dash-sec'; d.open = t in saved ? !!saved[t] : m.getAttribute('data-o') === '1';
      s.innerHTML = '<span>' + t.replace(/&/g, '&amp;').replace(/</g, '&lt;') + '</span><i class="chev" aria-hidden="true"></i>';
      d.appendChild(s);
      var body = document.createElement('div'); body.className = 'dash-body'; d.appendChild(body);
      m.parentNode.insertBefore(d, m);
      nodes.forEach(function (x) { body.appendChild(x); });
      m.remove();
      d.addEventListener('toggle', function () { saved[t] = d.open; try { localStorage.setItem(KEY, JSON.stringify(saved)); } catch (e) {} });
    });
    document.querySelectorAll('.dash-sec table.datatable').forEach(function (tb) {
      var rows = Array.prototype.filter.call(tb.tBodies[0].rows, function (r) { return r.cells.length > 1; });
      if (rows.length <= 5 || tb.closest('.tbl-wrap').nextElementSibling && tb.closest('.tbl-wrap').nextElementSibling.classList.contains('pager')) return;
      rows.slice(5).forEach(function (r) { r.style.display = 'none'; });
      var b = document.createElement('button'); b.type = 'button'; b.className = 'btn sm dash-more'; b.textContent = 'Show all ' + rows.length;
      var open = false;
      b.addEventListener('click', function () { open = !open; rows.slice(5).forEach(function (r) { r.style.display = open ? '' : 'none'; }); b.textContent = open ? 'Show fewer' : 'Show all ' + rows.length; });
      tb.closest('.tbl-wrap').after(b);
    });
  }
})();
/* the server draws charts for the width of the screen: tell it */
try { document.cookie = 'vw=' + window.innerWidth + ';path=/;max-age=31536000;SameSite=Lax'; } catch (e) {}
