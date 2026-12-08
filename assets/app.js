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
})();
