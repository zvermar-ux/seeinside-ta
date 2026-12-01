/* SeeInside Travel – client profile, wish list, offers to clients (no dependencies) */
(function () {
  'use strict';
  var A = window.STA_ACC || {}, T = A.i18n || {}, C = window.STA || {};
  function $(s, el) { return (el || document).querySelector(s); }
  function $$(s, el) { return Array.prototype.slice.call((el || document).querySelectorAll(s)); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function money(v, cur) {
    if (v === null || v === undefined || v === '') return '';
    var n = Number(v), s = n.toLocaleString('de-DE', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 });
    return cur === 'MKD' ? s + ' ден.' : (cur === 'USD' ? '$' : '€') + s;
  }
  function dm(x) { var p = String(x || '').slice(0, 10).split('-'); return p.length === 3 ? p[2] + '.' + p[1] + '.' + p[0] : ''; }
  function call(path, body, method) {
    var h = { 'Content-Type': 'application/json', Accept: 'application/json' };
    if (A.nonce) h['X-WP-Nonce'] = A.nonce;
    return fetch(A.rest + path, { method: method || 'POST', credentials: 'same-origin', headers: h, body: method === 'GET' ? undefined : JSON.stringify(body || {}) })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (b) { return { ok: r.ok, status: r.status, body: b }; }); });
  }
  function toast(t) {
    var el = $('.sta-toast') || document.body.appendChild(Object.assign(document.createElement('div'), { className: 'sta-toast', role: 'status' }));
    el.textContent = t; el.classList.add('is-on'); clearTimeout(el._t); el._t = setTimeout(function () { el.classList.remove('is-on'); }, 2600);
  }
  function msg(form, text, ok) { var m = $('[data-sta-msg]', form); if (m) m.innerHTML = text ? '<p class="sta-msg ' + (ok ? 'is-ok' : 'is-error') + '">' + esc(text) + '</p>' : ''; }
  function fdata(form) { var o = {}; new FormData(form).forEach(function (v, k) { o[k] = v; }); return o; }

  /* ---------- profile icon in the header, right of the magnifier ---------- */
  function placeIcon() {
    var tpl = $('template[data-sta-acc-icon]'); if (!tpl) return;
    var spots = $$('[data-sta-qs-open].is-in-header, .sta-qs-row > [data-sta-qs-open]');
    spots.forEach(function (q) {
      if (q.nextElementSibling && q.nextElementSibling.classList.contains('sta-acc-open')) return;
      var a = tpl.content.firstElementChild.cloneNode(true);
      ['sta-qs-desk', 'sta-qs-mob', 'is-in-header'].forEach(function (c) { if (q.classList.contains(c)) a.classList.add(c); });
      a.classList.add('is-in-header');
      q.parentNode.insertBefore(a, q.nextSibling);
    });
    if (!spots.length && !$('.sta-acc-open')) {
      var head = $('.elementor-location-header') || $('header.th-header, .th-header') || $('header');
      var tog = head && $$('.th-menu-toggle, .menu-toggle, .mobile-menu-toggle, [class*="hamburger"]', head).filter(function (x) { return x.offsetParent !== null; })[0];
      if (tog) { var a2 = tpl.content.firstElementChild.cloneNode(true); a2.classList.add('is-in-header'); tog.parentNode.insertBefore(a2, tog); }
    }
  }
  placeIcon(); setTimeout(placeIcon, 1600);

  /* ---------- wish list: heart on the cards and on the page of an offer ---------- */
  var LS = 'sta_wish';
  function localWish() { try { return JSON.parse(localStorage.getItem(LS) || '[]').map(Number).filter(Boolean); } catch (e) { return []; } }
  function saveLocal(l) { try { localStorage.setItem(LS, JSON.stringify(l.slice(0, 100))); } catch (e) {} }
  var wish = A.logged ? (A.wish || []).map(Number) : localWish();
  function paint() { $$('[data-sta-wish]').forEach(function (b) { var on = wish.indexOf(+b.dataset.staWish) > -1; b.classList.toggle('is-on', on); b.setAttribute('aria-pressed', on ? 'true' : 'false'); }); }
  if (A.wishOn && +A.single) {
    var h1 = $('.sta-hero h1, .sta-title, main h1, h1');
    if (h1 && !$('[data-sta-wish="' + A.single + '"]:not(.sta-c-media *)')) {
      var hb = document.createElement('button'); hb.type = 'button'; hb.className = 'sta-wish is-page'; hb.dataset.staWish = A.single;
      hb.setAttribute('aria-label', T.saved || 'Wish list');
      hb.innerHTML = '<svg class="sta-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20.5s-7.5-4.6-9.2-9.3C1.6 7.9 3.8 4.5 7.3 4.5c2 0 3.5 1.1 4.7 2.8 1.2-1.7 2.7-2.8 4.7-2.8 3.5 0 5.7 3.4 4.5 6.7-1.7 4.7-9.2 9.3-9.2 9.3Z"/></svg>';
      h1.classList.add('sta-has-wish'); h1.appendChild(hb);
    }
  }
  paint();
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-sta-wish]'); if (!b) return;
    e.preventDefault(); e.stopPropagation();
    var id = +b.dataset.staWish, on = wish.indexOf(id) > -1;
    wish = on ? wish.filter(function (x) { return x !== id; }) : [id].concat(wish);
    paint();
    if (A.logged) {
      call('wish', { id: id }).then(function (r) { if (r.ok && r.body.wish) { wish = r.body.wish.map(Number); paint(); } });
      toast(on ? T.removed : T.saved);
    } else {
      saveLocal(wish);
      toast(on ? T.removed : (T.saved + ' · ' + T.loginWish));
    }
  }, true);
  // logged in: the hearts saved on this device before join the profile
  if (A.logged) { var lw = localWish(); if (lw.length) call('wish', { sync: lw }).then(function (r) { if (r.ok) { try { localStorage.removeItem(LS); } catch (e) {} wish = (r.body.wish || []).map(Number); paint(); } }); }

  /* ---------- profile page: forms ---------- */
  $$('[data-sta-acc-form]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var kind = form.dataset.staAccForm, d = fdata(form);
      if (kind === 'register' || kind === 'login') d.wish = localWish();
      if (kind === 'profile') d.newsletter = $('[name="newsletter"]', form) && $('[name="newsletter"]', form).checked ? 1 : 0;
      if (kind === 'delete' && !window.confirm(T.confirmDelete)) return;
      var btn = $('[type="submit"]', form); btn.disabled = true; msg(form, '');
      call(kind, d).then(function (r) {
        btn.disabled = false;
        if (r.ok && r.body.url && kind !== 'profile') { try { localStorage.removeItem(LS); } catch (x) {} location.href = r.body.url; return; }
        msg(form, (r.body && r.body.message) || (r.ok ? '' : T.error), r.ok);
        if (r.ok && kind === 'profile') { $$('[type="password"]', form).forEach(function (p) { p.value = ''; }); }
      }).catch(function () { btn.disabled = false; msg(form, T.error, false); });
    });
  });
  $$('[data-sta-acc-logout]').forEach(function (b) { b.addEventListener('click', function () { call('logout').then(function (r) { location.href = (r.body && r.body.url) || '/'; }); }); });
  $$('[data-sta-acc-resend]').forEach(function (b) {
    b.addEventListener('click', function () { b.disabled = true; call('resend').then(function (r) { toast((r.body && r.body.message) || T.error); }); });
  });

  /* ---------- my bookings ---------- */
  var box = $('[data-sta-acc-bookings]');
  if (box) {
    var go = box.dataset.direct
      ? fetch(box.dataset.direct, { headers: { Accept: 'application/json' } }).then(function (r) { return r.json().then(function (b) { return { ok: r.ok, body: b }; }); })
      : call('bookings', null, 'GET');
    go.then(function (r) {
      if (!r.ok || !r.body || !r.body.data) { box.innerHTML = '<p class="sta-msg is-error">' + esc(T.unreachable) + '</p>'; return; }
      var bk = r.body.data.bookings || [], vs = r.body.data.visas || [], today = new Date().toISOString().slice(0, 10);
      if (!bk.length && !vs.length) { box.innerHTML = '<p class="sta-muted">' + esc(T.noBookings) + '</p>'; return; }
      var card = function (b) {
        var left = b.total != null ? Math.max(0, b.total - (b.paid || 0)) : null, st = (b.status && b.status.value) || '';
        return '<article class="sta-acc-item is-' + esc(st) + '">'
          + (b.image ? '<img src="' + esc(b.image) + '" alt="" loading="lazy">' : '<span class="sta-acc-noimg"></span>')
          + '<div><h4>' + esc(b.offer || '') + '</h4>'
          + '<p>' + esc([b.date_from ? dm(b.date_from) + (b.date_to ? ' – ' + dm(b.date_to) : '') : '', b.room || '', b.adults + ' ' + T.adults + (b.children ? ' + ' + b.children + ' ' + T.children : '')].filter(Boolean).join(' · ')) + '</p>'
          + '<p class="sta-acc-badges"><span class="sta-acc-st is-' + esc(st) + '">' + esc((b.status && b.status.label) || st) + '</span>'
          + (b.payment_status && b.payment_status.label ? '<span class="sta-acc-st is-pay-' + esc(b.payment_status.value) + '">' + esc(b.payment_status.label) + '</span>' : '') + '</p>'
          + (b.total != null ? '<p class="sta-acc-money">' + esc(T.total) + ': <b>' + money(b.total, b.currency) + '</b> · ' + esc(T.paid) + ': ' + money(b.paid || 0, b.currency) + (left > 0 ? ' · ' + esc(T.left) + ': <b class="is-left">' + money(left, b.currency) + '</b>' : '') + '</p>' : '')
          + '<small>' + esc(T.reference) + ': ' + esc(b.reference) + '</small></div>'
          + (b.manage_url ? '<a class="sta-btn" href="' + esc(b.manage_url) + '" target="_blank" rel="noopener">' + esc(T.details) + '</a>' : '') + '</article>';
      };
      var up = bk.filter(function (b) { return (b.date_to || b.date_from || today) >= today && (b.status && b.status.value) !== 'cancelled'; });
      var past = bk.filter(function (b) { return up.indexOf(b) < 0; });
      up.sort(function (a, b) { return String(a.date_from).localeCompare(String(b.date_from)); });
      var html = '';
      if (up.length) html += '<h4 class="sta-acc-sub">' + esc(T.upcoming) + '</h4><div class="sta-acc-list">' + up.map(card).join('') + '</div>';
      if (past.length) html += '<h4 class="sta-acc-sub">' + esc(T.past) + '</h4><div class="sta-acc-list">' + past.map(card).join('') + '</div>';
      if (vs.length) html += '<h4 class="sta-acc-sub">' + esc(T.visas) + '</h4><div class="sta-acc-list">' + vs.map(function (v) {
        return '<article class="sta-acc-item is-visa"><span class="sta-acc-noimg"></span><div><h4>' + esc(v.visa || '') + '</h4><p>' + esc(v.name || '') + '</p>'
          + '<p class="sta-acc-badges"><span class="sta-acc-st">' + esc((v.status && v.status.label) || '') + '</span></p>'
          + (v.amount != null ? '<p class="sta-acc-money">' + money(v.amount, v.currency) + '</p>' : '') + '<small>' + esc(T.reference) + ': ' + esc(v.reference) + '</small></div></article>';
      }).join('') + '</div>';
      box.innerHTML = html;
    }).catch(function () { box.innerHTML = '<p class="sta-msg is-error">' + esc(T.unreachable) + '</p>'; });
  }

  /* ---------- booking form: "Create my profile" ---------- */
  $$('[data-sta-acc-opt]').forEach(function (opt) {
    var form = opt.closest('form'), cb = $('[data-sta-acc-create]', opt), pw = $('[data-sta-acc-pw]', opt), pl = $('[data-sta-acc-pass]', opt);
    cb.addEventListener('change', function () { pl.hidden = !cb.checked; pw.required = cb.checked; if (cb.checked) pw.focus(); });
    form.addEventListener('submit', function (e) {
      if (cb.checked && pw.value.length < 8) { e.preventDefault(); e.stopImmediatePropagation(); pw.classList.add('is-invalid'); pw.focus(); }
    }, true);
    form.addEventListener('sta:booked', function (e) {
      if (!cb.checked || pw.value.length < 8) return;
      var c = (e.detail && e.detail.data && e.detail.data.customer) || {};
      fetch(A.rest + 'register', { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ name: c.name || '', email: c.email || '', phone: c.phone || '', password: pw.value, wish: localWish() }) })
        .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, status: r.status, body: b }; }); })
        .then(function (r) {
          var m = $('[data-sta-msg]', form); if (!m) return;
          var p = document.createElement('p'); p.className = 'sta-msg ' + (r.ok ? 'is-ok' : 'is-warn');
          p.innerHTML = esc(r.ok ? T.accCreated : (r.body && r.body.exists ? T.accExists : ((r.body && r.body.message) || T.error))) + ' <a href="' + esc(A.url) + '">' + esc(A.url.replace(/^https?:\/\//, '')) + '</a>';
          m.appendChild(p);
        }).catch(function () {});
      pw.value = ''; cb.checked = false; pl.hidden = true;
    });
  });

  /* ---------- staff: "Offer to a client" on a tour / apartment ---------- */
  var O = window.STA_OFR, dlg = $('[data-sta-ofr]');
  if (O && dlg) {
    var of = $('[data-sta-ofr-form]', dlg), done = $('[data-sta-ofr-done]', dlg);
    var open = function () { dlg.showModal ? dlg.showModal() : dlg.setAttribute('open', ''); };
    $$('[data-sta-ofr-open]').forEach(function (b) { b.addEventListener('click', open); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg || e.target.closest('[data-sta-ofr-close]')) dlg.close ? dlg.close() : dlg.removeAttribute('open'); });
    of.addEventListener('submit', function (e) {
      e.preventDefault();
      var d = fdata(of); d.item = +of.dataset.item; d.send = $('[name="send"]', of) && $('[name="send"]', of).checked ? 1 : 0;
      var btn = $('[type="submit"]', of); btn.disabled = true; msg(of, '');
      fetch(O.rest, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': O.nonce }, body: JSON.stringify(d) })
        .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, body: b }; }); })
        .then(function (r) {
          btn.disabled = false;
          if (!r.ok) { msg(of, (r.body && r.body.message) || T.error, false); return; }
          var b = r.body, text = O.msg.replace('%s', b.name ? ' ' + b.name : '') + '\n' + b.title + ' · ' + b.when + '\n' + b.url;
          $('[data-sta-ofr-url]', dlg).value = b.url;
          $('[data-sta-ofr-mail]', dlg).textContent = b.sent === true ? O.sent : (b.sent === false ? O.notSent : '');
          $('[data-sta-ofr-viber]', dlg).href = 'viber://forward?text=' + encodeURIComponent(text);
          $('[data-sta-ofr-wa]', dlg).href = 'https://wa.me/' + String(b.phone || '').replace(/[^0-9]/g, '') + '?text=' + encodeURIComponent(text);
          $('[data-sta-ofr-open-link]', dlg).href = b.url;
          $$('.sta-row, [type="submit"]', of).forEach(function (x) { x.hidden = true; });
          done.hidden = false;
        }).catch(function () { btn.disabled = false; msg(of, T.error, false); });
    });
    $('[data-sta-ofr-copy]', dlg).addEventListener('click', function () {
      var i = $('[data-sta-ofr-url]', dlg); i.select();
      (navigator.clipboard ? navigator.clipboard.writeText(i.value) : Promise.reject()).catch(function () { document.execCommand('copy'); });
      toast(O.copied);
    });
    $('[data-sta-ofr-new]', dlg).addEventListener('click', function () { $$('.sta-row, [type="submit"]', of).forEach(function (x) { x.hidden = false; }); done.hidden = true; msg(of, ''); });
  }

  /* ---------- client: the page opened from an offer – note on top of the form, everything filled in ---------- */
  var F = window.STA_OFFER;
  if (F) {
    var bf = $('form[data-sta-booking]:not([data-quick])');
    if (bf) {
      var tn = $('template[data-sta-ofr-note]');
      if (tn) { var h = $('.sta-h', bf); var note = tn.content.firstElementChild.cloneNode(true); if (h) h.parentNode.insertBefore(note, h.nextSibling); else bf.insertBefore(note, bf.firstChild); }
      var set = function (name, v, ev) { var el = $('[name="' + name + '"]', bf); if (el && v !== null && v !== undefined && v !== '') { el.value = v; el.dispatchEvent(new Event(ev || 'input', { bubbles: true })); } return el; };
      set('adults', F.adults); set('children', F.children);
      setTimeout(function () { $$('[name="children_ages[]"]', bf).forEach(function (x, k) { if (F.ages[k] !== undefined) { x.value = F.ages[k]; x.dispatchEvent(new Event('change', { bubbles: true })); } }); }, 50);
      if (F.type === 'tour' && F.dep) set('departure_id', F.dep, 'change');
      var term = $('[data-sta-term]', bf);
      if (term && F.term && term.value !== String(F.term)) { term.value = F.term; term.dispatchEvent(new Event('change', { bubbles: true })); }
      if (F.room) bf.dispatchEvent(new CustomEvent('sta:room', { detail: String(F.room) }));
      else if (!term) { var q = $('[data-sta-quote]', bf), df = $('[name="date_from"]', bf); if (q && df && df.value) q.click(); }
      var m = $('[name="message"]', bf); if (m && !m.value) m.value = F.message + '\n';
      ['name', 'email', 'phone'].forEach(function (k) { var el = $('[name="customer[' + k + ']"]', bf); if (el && !el.value && F[k]) el.value = F[k]; });
      setTimeout(function () { bf.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 400);
    }
  }
})();
