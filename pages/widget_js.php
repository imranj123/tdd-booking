<?php
declare(strict_types=1);

// Embeddable booking widget:
//   <script src="https://booking.thedifferencedigital.com/widget.js" data-property="serendib-hills" async></script>
// Options: data-lang="de" (default: the page's <html lang>), data-mode="inline" (search bar, default) or "button"; data-label="Book now"; data-target="_blank".
$origin = app_url();
$js = <<<'JS'
(function () {
  'use strict';
  var ORIGIN = __ORIGIN__;
  var scripts = document.querySelectorAll('script[data-property]');
  Array.prototype.forEach.call(scripts, function (s) {
    if (s.getAttribute('data-tdd-done')) return;
    s.setAttribute('data-tdd-done', '1');
    var slug = s.getAttribute('data-property');
    if (!/^[a-z0-9-]+$/.test(slug || '')) return;
    var mode = s.getAttribute('data-mode') === 'button' ? 'button' : 'inline';
    var target = s.getAttribute('data-target') === '_blank' ? '_blank' : '_self';
    var host = document.createElement('div');
    host.className = 'tdd-booking-widget';
    s.parentNode.insertBefore(host, s.nextSibling);
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
    var lang = (s.getAttribute('data-lang') || document.documentElement.lang || 'en').slice(0, 2).toLowerCase();
    fetch(ORIGIN + '/widget/' + slug + '.json?lang=' + encodeURIComponent(lang)).then(function (r) { return r.ok ? r.json() : null; }).then(function (p) {
      if (!p) return;
      var css = ':host{all:initial}*{box-sizing:border-box;font-family:"Plus Jakarta Sans",system-ui,-apple-system,Segoe UI,Roboto,sans-serif}' +
        '.w{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;padding:12px;border-radius:22px;background:#fff;box-shadow:0 10px 30px rgba(14,74,47,.14);border:1px solid #E3EADC}' +
        'label{display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:700;color:#5B6B60;flex:1 1 130px}' +
        'input,select{height:44px;border:1px solid #DCE5D4;border-radius:14px;padding:0 12px;font-size:15px;color:#13251B;background:#F7FAF4;width:100%}' +
        'label.s{flex:0 1 90px}button,a.b{height:46px;padding:0 22px;border:0;border-radius:999px;font-weight:800;font-size:15px;cursor:pointer;background:' + p.primary + ';color:' + p.ink + ';text-decoration:none;display:inline-flex;align-items:center;justify-content:center;flex:1 1 180px}';
      var style = '<style>' + css + '</style>';
      if (mode === 'button') {
        root.innerHTML = style + '<a class="b" target="' + target + '" rel="noopener"></a>';
        var a = root.querySelector('a'); a.href = p.url + (p.lang !== 'en' ? '?lang=' + p.lang : ''); a.textContent = s.getAttribute('data-label') || p.labels.book;
        return;
      }
      var opt = function (from, to, sel) { var o = ''; for (var i = from; i <= to; i++) o += '<option' + (i === sel ? ' selected' : '') + '>' + i + '</option>'; return o; };
      root.innerHTML = style + '<form class="w" target="' + target + '">' +
        '<label><span></span><input type="date" name="check_in" required min="' + p.today + '"></label>' +
        '<label><span></span><input type="date" name="check_out" required min="' + p.today + '"></label>' +
        '<label class="s"><span></span><select name="adults">' + opt(1, 20, 2) + '</select></label>' +
        '<label class="s"><span></span><select name="children">' + opt(0, 10, 0) + '</select></label>' +
        '<input type="hidden" name="lang"><button type="submit"></button></form>';
      var f = root.querySelector('form');
      var spans = f.querySelectorAll('label > span');
      [p.labels.check_in, p.labels.check_out, p.labels.adults, p.labels.children].forEach(function (t, i) { spans[i].textContent = t; });
      if (p.lang !== 'en') f.lang.value = p.lang; else f.lang.remove();
      f.action = p.url;
      f.querySelector('button').textContent = s.getAttribute('data-label') || p.labels.search;
      f.check_in.addEventListener('change', function () {
        if (!f.check_in.value) return;
        var d = new Date(f.check_in.value + 'T00:00:00'); d.setDate(d.getDate() + 1);
        var next = d.toISOString().slice(0, 10);
        f.check_out.min = next;
        if (!f.check_out.value || f.check_out.value <= f.check_in.value) f.check_out.value = next;
      });
    }).catch(function () {});
  });
})();
JS;
throw new Halt(200, str_replace('__ORIGIN__', e_json($origin), $js), ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=3600', 'Access-Control-Allow-Origin' => '*']);
