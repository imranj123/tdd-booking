<?php
declare(strict_types=1);

// Embeddable booking widget:
//   <script src="https://booking.thedifferencedigital.com/widget.js" data-property="serendib-hills" async></script>
// Options: data-lang="de" (default: the page's <html lang>), data-mode="inline" (search bar, default) or "button"; data-label="Book now";
// data-target="_blank" (new tab) or "popup" (animated booking pop-up on this website, only where feature widget_popup is on;
// otherwise a new tab). The pop-up loads the normal booking page in an iframe; payment always leaves it (see lib/growth.php).
$origin = app_url();
$js = <<<'JS'
(function () {
  'use strict';
  var ORIGIN = __ORIGIN__;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var scripts = document.querySelectorAll('script[data-property]');

  // ---------- the booking pop-up (one at a time) ----------
  var pop = null;
  function openPopup(url, p) {
    if (pop) return;
    var lastFocus = document.activeElement;
    var host = document.createElement('div');
    host.className = 'tdd-booking-popup';
    document.body.appendChild(host);
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
    var dur = reduce ? 0 : 1;
    root.innerHTML = '<style>' +
      ':host{all:initial}*{box-sizing:border-box;font-family:Poppins,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}' +
      '.bg{position:fixed;inset:0;z-index:2147483646;background:rgba(8,30,24,.55);opacity:0;transition:opacity ' + (.25 * dur) + 's ease}' +
      '.bg.in{opacity:1}' +
      '.dlg{position:fixed;z-index:2147483647;left:50%;top:50%;width:min(980px,calc(100vw - 32px));height:min(860px,calc(100vh - 48px));' +
        'background:#F8F1E3;border-radius:18px;overflow:hidden;box-shadow:0 30px 80px rgba(0,0,0,.35);display:flex;flex-direction:column;' +
        'transform:translate(-50%,-46%) scale(.96);opacity:0;transition:transform ' + (.34 * dur) + 's cubic-bezier(.2,.8,.2,1),opacity ' + (.24 * dur) + 's ease}' +
      '.dlg.in{transform:translate(-50%,-50%) scale(1);opacity:1}' +
      '@media(max-width:640px){.dlg{left:0;top:auto;bottom:0;width:100vw;height:calc(100% - 24px);border-radius:18px 18px 0 0;transform:translateY(100%);opacity:1}.dlg.in{transform:translateY(0)}}' +
      '.top{display:flex;align-items:center;gap:12px;padding:12px 14px 12px 20px;background:' + p.primary + ';color:' + p.ink + '}' +
      '.top b{flex:1;font-weight:500;font-size:16px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
      '.x{width:40px;height:40px;border:0;border-radius:10px;background:rgba(255,255,255,.16);color:inherit;font-size:22px;line-height:1;cursor:pointer;transition:background .15s,transform .15s}' +
      '.x:hover{background:rgba(255,255,255,.28)}.x:active{transform:scale(.92)}.x:focus-visible{outline:3px solid ' + p.accent + ';outline-offset:2px}' +
      '.bar{height:3px;background:' + p.accent + ';transform-origin:left;transform:scaleX(0);transition:transform 6s cubic-bezier(.1,.7,.2,1),opacity .3s}' +
      '.bar.go{transform:scaleX(.85)}.bar.done{transform:scaleX(1);opacity:0;transition:transform .25s,opacity .4s .25s}' +
      '.body{position:relative;flex:1;min-height:0}' +
      'iframe{position:absolute;inset:0;width:100%;height:100%;border:0;background:#F8F1E3;opacity:0;transition:opacity ' + (.3 * dur) + 's ease}' +
      'iframe.on{opacity:1}' +
      '.load{position:absolute;inset:0;padding:24px;display:flex;flex-direction:column;gap:14px;transition:opacity .25s}' +
      '.load.off{opacity:0;pointer-events:none}' +
      '.spin{display:flex;align-items:center;gap:12px;color:#55524B;font-size:15px}' +
      '.ring{width:26px;height:26px;border-radius:50%;border:3px solid rgba(11,77,59,.18);border-top-color:' + p.primary + ';animation:sp .8s linear infinite}' +
      '.sk{height:92px;border-radius:16px;background:linear-gradient(90deg,#EFE5D0 0%,#fbf6ec 40%,#EFE5D0 80%);background-size:200% 100%;animation:sh 1.3s ease-in-out infinite}' +
      '.sk.s{height:48px;width:60%}' +
      '.slow{display:none;color:#55524B;font-size:14px}.slow.on{display:block}.slow a{color:' + p.primary + ';font-weight:500}' +
      '@keyframes sp{to{transform:rotate(360deg)}}@keyframes sh{0%{background-position:100% 0}100%{background-position:-100% 0}}' +
      '@media(prefers-reduced-motion:reduce){.ring,.sk{animation:none}.bar{transition:none}}' +
      '</style>' +
      '<div class="bg"></div><div class="dlg" role="dialog" aria-modal="true"><div class="top"><b></b><button class="x" type="button">&times;</button></div>' +
      '<div class="bar"></div><div class="body"><div class="load" aria-live="polite"><div class="spin"><span class="ring"></span><span class="lt"></span></div>' +
      '<div class="sk s"></div><div class="sk"></div><div class="sk"></div><div class="sk"></div>' +
      '<p class="slow"><span class="st"></span> <a target="_blank" rel="noopener"></a></p></div>' +
      '<iframe title="" allow="payment"></iframe></div></div>';
    var $ = function (s) { return root.querySelector(s); };
    var bg = $('.bg'), dlg = $('.dlg'), frame = $('iframe'), load = $('.load'), bar = $('.bar'), slow = $('.slow');
    $('.top b').textContent = p.name;
    dlg.setAttribute('aria-label', p.name);
    frame.title = p.name;
    $('.x').setAttribute('aria-label', p.close);
    $('.lt').textContent = p.loading;
    $('.st').textContent = p.slow;
    var nt = $('.slow a'); nt.textContent = p.newtab; nt.href = url;
    var oldOverflow = document.documentElement.style.overflow;
    document.documentElement.style.overflow = 'hidden';

    var ready = false;
    function shown() {
      if (ready) return; ready = true;
      bar.classList.add('done'); load.classList.add('off'); frame.classList.add('on');
    }
    function onMsg(e) {
      if (e.origin !== ORIGIN || e.source !== frame.contentWindow || !e.data || typeof e.data !== 'object') return;
      if (e.data.isthoppu === 'ready' || e.data.isthoppu === 'blocked') shown();
      if (e.data.isthoppu === 'newtab') close();
    }
    window.addEventListener('message', onMsg);
    // A page that loads without saying "ready" (e.g. the browser refused the frame) shows the new-tab link after 10 s.
    var slowT = setTimeout(function () { if (!ready) slow.classList.add('on'); }, 10000);
    frame.addEventListener('load', function () { setTimeout(function () { if (!ready) slow.classList.add('on'); }, 2500); });
    function onKey(e) {
      if (e.key === 'Escape') close();
    }
    document.addEventListener('keydown', onKey);
    function close() {
      if (!pop) return;
      pop = null;
      clearTimeout(slowT);
      window.removeEventListener('message', onMsg);
      document.removeEventListener('keydown', onKey);
      bg.classList.remove('in'); dlg.classList.remove('in');
      setTimeout(function () {
        host.remove();
        document.documentElement.style.overflow = oldOverflow;
        if (lastFocus && lastFocus.focus) lastFocus.focus();
      }, reduce ? 0 : 320);
    }
    $('.x').addEventListener('click', close);
    bg.addEventListener('click', close);
    pop = { close: close };
    frame.src = url;
    requestAnimationFrame(function () { requestAnimationFrame(function () {
      bg.classList.add('in'); dlg.classList.add('in'); bar.classList.add('go'); $('.x').focus();
    }); });
  }

  // ---------- the widget on the page ----------
  Array.prototype.forEach.call(scripts, function (s) {
    if (s.getAttribute('data-tdd-done')) return;
    s.setAttribute('data-tdd-done', '1');
    var slug = s.getAttribute('data-property');
    if (!/^[a-z0-9-]+$/.test(slug || '')) return;
    var mode = s.getAttribute('data-mode') === 'button' ? 'button' : 'inline';
    var want = s.getAttribute('data-target');
    var host = document.createElement('div');
    host.className = 'tdd-booking-widget';
    s.parentNode.insertBefore(host, s.nextSibling);
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
    var lang = (s.getAttribute('data-lang') || document.documentElement.lang || 'en').slice(0, 2).toLowerCase();
    fetch(ORIGIN + '/widget/' + slug + '.json?lang=' + encodeURIComponent(lang)).then(function (r) { return r.ok ? r.json() : null; }).then(function (p) {
      if (!p) return;
      var popup = want === 'popup' && p.popup && !!document.body.attachShadow;
      var target = want === '_blank' || (want === 'popup' && !popup) ? '_blank' : '_self';
      var css = ':host{all:initial}*{box-sizing:border-box;font-family:Poppins,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}' +
        '.w{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;padding:12px;border-radius:16px;background:#fff;box-shadow:0 10px 30px rgba(11,77,59,.14);border:1px solid #EFE5D0;animation:in .45s cubic-bezier(.2,.8,.2,1) both}' +
        'label{display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:500;color:#55524B;flex:1 1 130px}' +
        'input,select{height:46px;border:1px solid #E3D9C5;border-radius:10px;padding:0 12px;font-size:16px;color:#1E1E1E;background:#FBF8F1;width:100%;transition:border-color .15s,box-shadow .15s}' +
        'input:focus,select:focus{outline:0;border-color:' + p.primary + ';box-shadow:0 0 0 3px rgba(217,179,122,.45)}' +
        'label.s{flex:0 1 90px}' +
        'button,a.b{position:relative;overflow:hidden;height:46px;padding:0 22px;border:0;border-radius:10px;font-weight:500;font-size:15px;cursor:pointer;background:' + p.primary + ';color:' + p.ink + ';text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:8px;flex:1 1 180px;' +
          'transition:transform .15s ease,box-shadow .2s ease,filter .2s;box-shadow:0 4px 14px rgba(0,0,0,.12)}' +
        'a.b{animation:in .45s cubic-bezier(.2,.8,.2,1) both}' +
        'button:hover,a.b:hover{transform:translateY(-1px);box-shadow:0 8px 20px rgba(0,0,0,.18);filter:brightness(1.05)}' +
        'button:active,a.b:active{transform:translateY(0) scale(.98)}' +
        'button:focus-visible,a.b:focus-visible{outline:3px solid ' + p.accent + ';outline-offset:2px}' +
        '.busy::after{content:"";width:16px;height:16px;border-radius:50%;border:2px solid currentColor;border-right-color:transparent;animation:sp .7s linear infinite}' +
        '@keyframes in{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}@keyframes sp{to{transform:rotate(360deg)}}' +
        '@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}';
      var style = '<style>' + css + '</style>';
      // Show the button busy for a moment so the guest sees their press was taken.
      var busy = function (el) { el.classList.add('busy'); setTimeout(function () { el.classList.remove('busy'); }, 900); };
      if (mode === 'button') {
        root.innerHTML = style + '<a class="b" target="' + target + '" rel="noopener"></a>';
        var a = root.querySelector('a'); a.href = p.url + (p.lang !== 'en' ? '?lang=' + p.lang : ''); a.textContent = s.getAttribute('data-label') || p.labels.book;
        if (popup) a.addEventListener('click', function (e) { e.preventDefault(); busy(a); openPopup(a.href, p); });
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
      var btn = f.querySelector('button');
      btn.textContent = s.getAttribute('data-label') || p.labels.search;
      f.check_in.addEventListener('change', function () {
        if (!f.check_in.value) return;
        var d = new Date(f.check_in.value + 'T00:00:00'); d.setDate(d.getDate() + 1);
        var next = d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
        f.check_out.min = next;
        if (!f.check_out.value || f.check_out.value <= f.check_in.value) f.check_out.value = next;
      });
      f.addEventListener('submit', function (e) {
        busy(btn);
        if (!popup) return;
        e.preventDefault();
        var q = [];
        Array.prototype.forEach.call(f.elements, function (el) { if (el.name) q.push(encodeURIComponent(el.name) + '=' + encodeURIComponent(el.value)); });
        openPopup(p.url + '?' + q.join('&'), p);
      });
    }).catch(function () {});
  });
})();
JS;
throw new Halt(200, str_replace('__ORIGIN__', e_json($origin), $js), ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=3600', 'Access-Control-Allow-Origin' => '*']);
