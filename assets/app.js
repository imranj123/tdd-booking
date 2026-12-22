// TDD Booking — small progressive enhancements. Everything works without JS.
(function () {
  'use strict';

  // Mobile sidebar
  var toggle = document.querySelector('[data-nav-toggle]');
  var sidebar = document.getElementById('sidebar');
  if (toggle && sidebar) {
    toggle.addEventListener('click', function () {
      var open = sidebar.classList.toggle('open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && sidebar.classList.contains('open')) { sidebar.classList.remove('open'); toggle.setAttribute('aria-expanded', 'false'); toggle.focus(); }
    });
  }

  // Submit a form when its select changes (property switcher, role and SSL pickers)
  document.querySelectorAll('select[data-autosubmit]').forEach(function (s) {
    s.addEventListener('change', function () { if (s.form) s.form.requestSubmit ? s.form.requestSubmit() : s.form.submit(); });
  });

  // Confirm before destructive actions
  document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) { if (!window.confirm(f.getAttribute('data-confirm'))) e.preventDefault(); });
  });

  // Copy buttons next to read-only inputs
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var input = b.parentElement.querySelector('input');
      if (!input) return;
      input.select();
      var done = function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy'; }, 1800); };
      if (navigator.clipboard) navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
      else { document.execCommand('copy'); done(); }
    });
  });

  // Close the account menu when clicking elsewhere
  document.addEventListener('click', function (e) {
    document.querySelectorAll('details.menu[open]').forEach(function (d) { if (!d.contains(e.target)) d.removeAttribute('open'); });
  });

  // Live colour value next to colour pickers
  document.querySelectorAll('.color-row input[type=color]').forEach(function (c) {
    c.addEventListener('input', function () {
      var code = c.parentElement.querySelector('code'); if (code) code.textContent = c.value.toUpperCase();
      if (c.name === 'primary_color') document.documentElement.style.setProperty('--brand', c.value);
      if (c.name === 'secondary_color') document.documentElement.style.setProperty('--brand-2', c.value);
    });
  });

  // Hold countdown on the review page: data-countdown = seconds left.
  document.querySelectorAll('[data-countdown]').forEach(function (el) {
    var end = Date.now() + parseInt(el.getAttribute('data-countdown'), 10) * 1000;
    var out = el.querySelector('[data-countdown-text]');
    var tick = function () {
      var s = Math.max(0, Math.round((end - Date.now()) / 1000));
      out.textContent = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
      if (s <= 60) el.classList.add('urgent');
      if (s === 0) {
        el.hidden = true;
        var x = el.parentElement.querySelector('.hold-expired'); if (x) x.hidden = false;
        document.querySelectorAll('.pay-box').forEach(function (b) { b.hidden = true; });
        return;
      }
      setTimeout(tick, 1000);
    };
    tick();
  });

  // Guest search: check-out follows check-in.
  var sin = document.getElementById('s_in'), sout = document.getElementById('s_out');
  if (sin && sout) sin.addEventListener('change', function () {
    if (!sin.value) return;
    var d = new Date(sin.value + 'T00:00:00'); d.setDate(d.getDate() + 1);
    var next = d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
    sout.min = next;
    if (!sout.value || sout.value <= sin.value) sout.value = next;
  });

  // Drag to reorder: [data-sortable] list of [data-id] items; on drop, posts the new order with the form named in data-sort-form.
  document.querySelectorAll('[data-sortable]').forEach(function (list) {
    var form = document.getElementById(list.getAttribute('data-sort-form'));
    var dragged = null;
    list.addEventListener('dragstart', function (e) {
      var li = e.target.closest('[data-id]'); if (!li || li.parentElement !== list) return;
      dragged = li; li.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
      try { e.dataTransfer.setData('text/plain', li.getAttribute('data-id')); } catch (x) {}
    });
    list.addEventListener('dragover', function (e) {
      if (!dragged) return;
      e.preventDefault();
      var over = e.target.closest('[data-id]');
      if (!over || over === dragged || over.parentElement !== list) return;
      var r = over.getBoundingClientRect();
      var after = list.classList.contains('photo-grid') ? (e.clientX - r.left) > r.width / 2 : (e.clientY - r.top) > r.height / 2;
      list.insertBefore(dragged, after ? over.nextSibling : over);
    });
    list.addEventListener('dragend', function () {
      if (!dragged) return;
      dragged.classList.remove('dragging'); dragged = null;
      if (!form) return;
      form.querySelectorAll('input[name="order[]"]').forEach(function (i) { i.remove(); });
      list.querySelectorAll(':scope > [data-id]').forEach(function (li) {
        var i = document.createElement('input'); i.type = 'hidden'; i.name = 'order[]'; i.value = li.getAttribute('data-id'); form.appendChild(i);
      });
      form.submit();
    });
  });

  // Calendar: tap a night then another to pick a range (fills the block form); tap a booked night for its summary.
  var cal = document.querySelector('[data-calendar]');
  if (cal) {
    var bf = document.getElementById('block-form');
    var pop = document.getElementById('cal-pop');
    var anchor = null;
    var clearSel = function () { cal.querySelectorAll('td.sel').forEach(function (td) { td.classList.remove('sel'); }); };
    var showPop = function (data) {
      var b = JSON.parse(data);
      pop.querySelector('#cal-pop-ref').textContent = b.ref;
      pop.querySelector('[data-f=guest]').textContent = b.guest + ' · ' + b.guests;
      pop.querySelector('[data-f=dates]').textContent = b.in + ' → ' + b.out;
      pop.querySelector('[data-f=meta]').textContent = b.status;
      pop.querySelector('[data-f=link]').setAttribute('href', '/dashboard/bookings/' + b.id);
      pop.hidden = false;
      pop.querySelector('[data-pop-close]').focus();
    };
    if (pop) pop.querySelector('[data-pop-close]').addEventListener('click', function () { pop.hidden = true; });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && pop) pop.hidden = true; });
    cal.addEventListener('click', function (e) {
      var td = e.target.closest('td[data-date]'); if (!td) return;
      if (td.hasAttribute('data-booking')) { showPop(td.getAttribute('data-booking')); return; }
      if (!bf) return;
      var unit = td.parentElement.getAttribute('data-unit');
      var date = td.getAttribute('data-date');
      var box = bf.querySelector('input[name="units[]"][value="' + unit + '"]');
      if (!anchor) {
        clearSel();
        bf.querySelectorAll('input[name="units[]"]').forEach(function (b) { b.checked = false; });
        anchor = date; bf.from.value = date; bf.to.value = date; td.classList.add('sel');
      } else {
        var a = anchor < date ? anchor : date, z = anchor < date ? date : anchor;
        bf.from.value = a; bf.to.value = z; anchor = null;
        td.parentElement.querySelectorAll('td[data-date]').forEach(function (c) { var d = c.getAttribute('data-date'); if (d >= a && d <= z) c.classList.add('sel'); });
      }
      if (box) box.checked = true;
    });
  }

  // PayHere redirect page: submit the signed form straight away.
  document.querySelectorAll('form[data-autosubmit]').forEach(function (f) { setTimeout(function () { f.submit(); }, 400); });
  // Payment return page: poll the booking status (the page never confirms anything itself).
  document.querySelectorAll('[data-poll]').forEach(function (el) {
    var tries = 0;
    (function tick() {
      fetch(el.getAttribute('data-poll'), { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
        if (d.final) { window.location.href = el.getAttribute('data-poll-done'); return; }
        if (++tries < 60) setTimeout(tick, 3000);
      }).catch(function () { if (++tries < 60) setTimeout(tick, 5000); });
    })();
  });

  // Gallery filter chips (data-filter) on the guest landing page.
  document.querySelectorAll('.gal-filter').forEach(function (bar) {
    var grid = bar.parentElement.querySelector('.gal-grid');
    bar.addEventListener('click', function (e) {
      var b = e.target.closest('[data-filter]'); if (!b || !grid) return;
      bar.querySelectorAll('.chip').forEach(function (c) { c.classList.toggle('on', c === b); });
      var f = b.getAttribute('data-filter');
      grid.querySelectorAll('a').forEach(function (a) { a.hidden = !!f && a.getAttribute('data-cat') !== f; });
    });
  });

  // Full-screen lightbox with keyboard and swipe. Links: a[data-lightbox] inside [data-gallery].
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-lightbox]'); if (!a) return;
    e.preventDefault();
    var g = a.closest('[data-gallery]') || document;
    var list = Array.prototype.filter.call(g.querySelectorAll('a[data-lightbox]'), function (x) { return !x.hidden; });
    var i = list.indexOf(a), back = document.activeElement;
    var box = document.createElement('div');
    box.className = 'lb'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true');
    box.innerHTML = '<img alt=""><button class="lb-x" aria-label="Close">×</button><button class="lb-p" aria-label="Previous">‹</button><button class="lb-n" aria-label="Next">›</button><span class="lb-c"></span>';
    var img = box.querySelector('img'), c = box.querySelector('.lb-c');
    var show = function (k) { i = (k + list.length) % list.length; img.src = list[i].href; var t = list[i].querySelector('img'); img.alt = t ? t.alt : ''; c.textContent = (i + 1) + ' / ' + list.length; };
    var close = function () { document.removeEventListener('keydown', key); box.remove(); document.body.style.overflow = ''; if (back) back.focus(); };
    var key = function (ev) { if (ev.key === 'Escape') close(); if (ev.key === 'ArrowLeft') show(i - 1); if (ev.key === 'ArrowRight') show(i + 1); };
    box.querySelector('.lb-x').onclick = close;
    box.querySelector('.lb-p').onclick = function () { show(i - 1); };
    box.querySelector('.lb-n').onclick = function () { show(i + 1); };
    box.addEventListener('click', function (ev) { if (ev.target === box) close(); });
    var x0 = null;
    box.addEventListener('touchstart', function (ev) { x0 = ev.touches[0].clientX; }, { passive: true });
    box.addEventListener('touchend', function (ev) { if (x0 === null) return; var dx = ev.changedTouches[0].clientX - x0; if (Math.abs(dx) > 40) show(dx > 0 ? i - 1 : i + 1); x0 = null; });
    document.addEventListener('keydown', key);
    document.body.appendChild(box); document.body.style.overflow = 'hidden';
    show(i); box.querySelector('.lb-x').focus();
  });

  // Bulk photo upload with progress: sends one file at a time, then reloads.
  document.querySelectorAll('form[data-bulk-upload]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      var input = f.querySelector('input[type=file]');
      if (!window.FormData || !window.XMLHttpRequest || !input.files.length) return;
      e.preventDefault();
      var files = Array.prototype.slice.call(input.files), done = 0;
      var bar = document.createElement('div'); bar.className = 'upload-progress'; bar.innerHTML = '<span></span>';
      var txt = document.createElement('p'); txt.className = 'muted small';
      f.appendChild(bar); f.appendChild(txt);
      f.querySelector('button').disabled = true;
      var next = function () {
        if (done >= files.length) { window.location.reload(); return; }
        var fd = new FormData();
        fd.append('_token', f.querySelector('[name=_token]').value); fd.append('do', 'photo_upload'); fd.append('photos[]', files[done]);
        var cat = f.querySelector('[name=category]'); if (cat) fd.append('category', cat.value);
        var x = new XMLHttpRequest();
        x.open('POST', f.action);
        x.upload.onprogress = function (ev) { if (ev.lengthComputable) bar.firstChild.style.width = ((done + ev.loaded / ev.total) / files.length * 100) + '%'; };
        x.onloadend = function () { done++; txt.textContent = done + ' / ' + files.length; bar.firstChild.style.width = (done / files.length * 100) + '%'; next(); };
        x.send(fd);
      };
      txt.textContent = '0 / ' + files.length;
      next();
    });
  });
  // Owner phone app: the worker only keeps the offline page and static files (see owner_app_worker in lib/growth.php).
  if (document.body.dataset.sw && 'serviceWorker' in navigator) {
    window.addEventListener('load', function () { navigator.serviceWorker.register(document.body.dataset.sw, { scope: '/' }).catch(function () {}); });
  }
  // Feature switches (/admin/features): ticking a property saves at once as "Chosen properties".
  document.querySelectorAll('form[data-autosave]').forEach(function (form) {
    form.addEventListener('change', function (e) {
      if (e.target.name !== 'property_ids[]') return;
      form.querySelector('[name=mode_default]').value = 'selected';
      form.classList.add('saving');
      form.submit();
    });
    form.addEventListener('submit', function () { form.classList.add('saving'); });
  });
  // Search on /admin/features: filters the cards while typing. Every word must be in the name or description.
  // A save reloads the page (address ends in #f-…), so the search is kept for that one reload.
  var fs = document.querySelector('[data-feature-search]');
  if (fs) {
    var fq = fs.querySelector('input'), fmsg = fs.querySelector('[role=status]');
    var fcards = Array.prototype.map.call(document.querySelectorAll('.feature-card'), function (c) {
      return { el: c, text: (c.querySelector('h2').textContent + ' ' + c.querySelector('p').textContent).toLowerCase() };
    });
    var ffilter = function () {
      var words = fq.value.toLowerCase().split(/\s+/).filter(Boolean), n = 0;
      fcards.forEach(function (c) {
        var ok = words.every(function (w) { return c.text.indexOf(w) !== -1; });
        c.el.hidden = !ok; if (ok) n++;
      });
      fmsg.textContent = !words.length ? fcards.length + ' features' : n ? n + ' of ' + fcards.length + ' features' : 'No features match. Try another word.';
    };
    try {
      if (location.hash.indexOf('#f-') === 0) fq.value = sessionStorage.getItem('featureSearch') || '';
      sessionStorage.removeItem('featureSearch');
    } catch (e) {}
    fs.hidden = false;
    fq.addEventListener('input', ffilter);
    document.querySelectorAll('.feature-card').forEach(function (c) {
      var keep = function () { try { sessionStorage.setItem('featureSearch', fq.value); } catch (e) {} };
      c.addEventListener('submit', keep);
      c.addEventListener('change', keep, true); // form.submit() after a tick fires no submit event
    });
    ffilter();
    if (fq.value && location.hash) { var ft = document.getElementById(location.hash.slice(1)); if (ft) ft.scrollIntoView(); }
  }
  // Inside the widget's booking pop-up (see lib/growth.php): tell the widget we loaded, and check that our pop-up
  // cookie comes back. If the browser blocks it, bookings can't work in the pop-up, so offer a new tab instead.
  var emb = document.body.dataset.embed;
  if (emb && window.parent !== window) {
    var ping = function (kind) { try { window.parent.postMessage({ isthoppu: kind }, '*'); } catch (e) {} };
    ping('ready');
    var check = document.body.dataset.embedCheck;
    if (check) {
      fetch(check, { headers: { 'X-Isthoppu-Embed': '1' }, credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (d && d.ok) return;
          var parts = emb.split('|');
          var box = document.createElement('div');
          box.className = 'embed-fallback';
          var p = document.createElement('p'); p.textContent = parts[0];
          var a = document.createElement('a'); a.className = 'btn accent lg'; a.target = '_blank'; a.rel = 'noopener';
          a.href = location.href; a.textContent = parts[1];
          a.addEventListener('click', function () { ping('newtab'); });
          box.appendChild(p); box.appendChild(a);
          document.body.appendChild(box);
          ping('blocked');
        }).catch(function () {});
    }
  }
})();
