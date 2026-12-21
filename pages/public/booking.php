<?php
declare(strict_types=1);

// Guest booking flow for one property. $params: property, base ('' on a custom domain, '/{slug}' on the platform), sub.
//   ''               search, then results when dates are given
//   'details'        GET: guest details form · POST: create the 15-minute hold
//   'review/{token}' review & pay · 'payment/{token}' PayHere return (polls only) · 'status/{token}' JSON
//   'cancel/{token}' PayHere cancel (releases hold) · 'manage/{token}' guest manage page (+ /voucher)
$p = $params['property'];
$base = $params['base'];
$sub = $params['sub'];
$pid = (int)$p['id'];
$cur = $p['currency'];
$embed = embed_allowed($p); // inside the widget pop-up on the property's website
if ($embed) { $_SESSION['embed_ok'] = 1; $GLOBALS['__embed_check'] = $base . '/embed-check'; }
// The pop-up asks this once: did our pop-up cookie come back? If not (the browser blocks it), it offers a new tab.
if ($sub === 'embed-check') throw new Halt(200, e_json(['ok' => !empty($_SESSION['embed_ok'])]), ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);

// Language and display currency: ?lang= / ?cur= (remembered in a cookie) → cookie → browser.
$accept = (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
set_lang(resolve_lang($p, $_GET, $_COOKIE, $accept));
if (($_GET['lang'] ?? '') === lang()) set_app_cookie(LANG_COOKIE, lang(), time() + 365 * 86400);
$GLOBALS['__display_cur'] = resolve_currency($p, $_GET, $_COOKIE, $accept, lang());
if (strtoupper((string)($_GET['cur'] ?? '')) === $GLOBALS['__display_cur']) set_app_cookie(CURRENCY_COOKIE, $GLOBALS['__display_cur'], time() + 365 * 86400);
$T = fn(string $s, array $v = []) => h(t($s, $v));
$pT = tr_row($pid, 'property', $p);

$url = fn(string $path = '', array $q = []) => (($base . $path) ?: '/') . ($q ? '?' . http_build_query($q) : '');
$sq = fn(array $s) => $s['query'] ?? ['check_in' => $s['check_in'], 'check_out' => $s['check_out'], 'adults' => $s['adults'], 'children' => $s['children']];
$wa = preg_replace('/\D/', '', (string)$p['whatsapp']);
$photos = rows('SELECT * FROM property_photos WHERE property_id = ? ORDER BY sort_order, id', [$pid]);
$img = function (array $ph, string $sizes = '100vw', bool $lazy = true, string $alt = '') use ($pid): string {
    $lg = photo_url($pid, $ph['path']);
    $th = photo_url($pid, $ph['thumb_path'] ?: $ph['path']);
    $set = $th !== $lg ? ' srcset="' . h($th) . ' 400w, ' . h($lg) . ' 1600w" sizes="' . h($sizes) . '"' : '';
    return '<img src="' . h($lg) . '"' . $set . ' alt="' . h($ph['alt'] ?: $alt) . '"' . ($lazy ? ' loading="lazy" decoding="async"' : ' fetchpriority="high"') . '>';
};

$contact = function () use ($p, $wa, $T): void { ?>
  <div class="public-actions">
    <?php if ($wa): ?><a class="btn accent" href="https://wa.me/<?= h($wa) ?>" rel="noopener"><?= $T('WhatsApp us') ?></a><?php endif; ?>
    <?php if ($p['phone']): ?><a class="btn" href="tel:<?= h(preg_replace('/[^\d+]/', '', $p['phone'])) ?>"><?= $T('Call {phone}', ['phone' => $p['phone']]) ?></a><?php endif; ?>
    <?php if ($p['email']): ?><a class="btn ghost" href="mailto:<?= h($p['email']) ?>"><?= $T('Email us') ?></a><?php endif; ?>
  </div>
<?php };

$enquiryForm = function () use ($p, $pid, $url, $T): void {
    if (!feature_on('enquiries', $pid) || !empty($p['is_demo'])) return;
    $old = $_SESSION['enquiry_form'] ?? ['v' => [], 'e' => []];
    unset($_SESSION['enquiry_form']);
    $v = $old['v'] + ['adults' => '2', 'children' => '0'];
    $e = array_map('t', $old['e']); ?>
  <form method="post" action="<?= h($url('/enquiry')) ?>" class="form enquiry-form" novalidate><?= csrf_field() ?>
    <h3><?= $T('Send us a question') ?></h3>
    <div class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
    <div class="grid-2"><?= field('name', ['label' => t('Full name'), 'required' => true, 'maxlen' => 150, 'id' => 'eq_name'], $v['name'] ?? '', $e['name'] ?? null) ?>
      <?= field('email', ['label' => t('Email'), 'type' => 'email', 'required' => true, 'maxlen' => 190, 'id' => 'eq_email'], $v['email'] ?? '', $e['email'] ?? null) ?>
      <?= field('check_in', ['label' => t('Check-in'), 'type' => 'date', 'id' => 'eq_in'], $v['check_in'] ?? '', $e['check_in'] ?? null) ?>
      <?= field('check_out', ['label' => t('Check-out'), 'type' => 'date', 'id' => 'eq_out'], $v['check_out'] ?? '', $e['check_out'] ?? null) ?>
      <?= field('adults', ['label' => t('Adults'), 'type' => 'int', 'id' => 'eq_ad'], $v['adults'], $e['adults'] ?? null) ?>
      <?= field('children', ['label' => t('Children'), 'type' => 'int', 'id' => 'eq_ch'], $v['children'], $e['children'] ?? null) ?></div>
    <?= field('phone', ['label' => t('Phone (WhatsApp if you have it)'), 'type' => 'tel', 'maxlen' => 40, 'id' => 'eq_phone'], $v['phone'] ?? '', $e['phone'] ?? null) ?>
    <?= field('message', ['label' => t('Your question'), 'type' => 'textarea', 'rows' => 4, 'required' => true, 'maxlen' => 2000, 'id' => 'eq_msg'], $v['message'] ?? '', $e['message'] ?? null) ?>
    <button class="btn accent" type="submit"><?= $T('Send') ?></button>
  </form>
<?php };

$searchForm = function (array $v, array $errors = [], bool $compact = false) use ($url, $p, $T): void {
    $today = property_today($p); ?>
  <form method="get" action="<?= h($url()) ?>" class="search-bar<?= $compact ? ' compact' : '' ?>" role="search" aria-label="<?= $T('Check availability') ?>">
    <div class="sf<?= isset($errors['check_in']) ? ' has-error' : '' ?>"><label for="s_in"><?= $T('Check-in') ?></label><input type="date" id="s_in" name="check_in" min="<?= h($today) ?>" value="<?= h($v['check_in'] ?? '') ?>" required></div>
    <div class="sf<?= isset($errors['check_out']) ? ' has-error' : '' ?>"><label for="s_out"><?= $T('Check-out') ?></label><input type="date" id="s_out" name="check_out" min="<?= h($today) ?>" value="<?= h($v['check_out'] ?? '') ?>" required></div>
    <div class="sf sm"><label for="s_ad"><?= $T('Adults') ?></label><select id="s_ad" name="adults"><?php for ($i = 1; $i <= 20; $i++): ?><option<?= (int)($v['adults'] ?? 2) === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select></div>
    <div class="sf sm"><label for="s_ch"><?= $T('Children') ?></label><select id="s_ch" name="children"><?php for ($i = 0; $i <= 10; $i++): ?><option<?= (int)($v['children'] ?? 0) === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select></div>
    <button class="btn accent" type="submit"><?= $T('Check availability') ?></button>
  </form>
  <?php if ($errors): ?><div class="flash err" role="alert"><?= h(implode(' ', array_map('t', $errors))) ?></div><?php endif;
};

// $seo: path (indexable page) or none (noindex), description, image, jsonld.
$head = function (string $title, array $seo = []) use ($p, $T, $cur): void {
    $full = $title === $p['name'] || !empty($seo['full_title']);
    layout_start($title, ['zone' => 'public', 'property' => $p, 'full_title' => $full, 'head' => seo_head($p, $full ? $title : $title . ' · ' . $p['name'], $seo)]);
    $keep = array_diff_key($_GET, ['lang' => 1, 'cur' => 1]); ?>
  <header class="g-head">
    <a class="g-brand" href="<?= h($GLOBALS['__g_home']) ?>"><?php if ($logo = logo_url($p)): ?><img src="<?= h($logo) ?>" alt=""><?php endif; ?><span><?= h($p['name']) ?></span></a>
    <form method="get" class="g-prefs" aria-label="<?= $T('Language and currency') ?>">
      <?php foreach ($keep as $k => $val): if (is_array($val)) { foreach ($val as $i => $vv) if (!is_array($vv)) echo '<input type="hidden" name="' . h($k) . '[' . h((string)$i) . ']" value="' . h((string)$vv) . '">'; continue; } ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$val) ?>"><?php endforeach; ?>
      <?php if (count(property_languages($p)) > 1): ?><label class="sr-only" for="g_lang"><?= $T('Language') ?></label><select id="g_lang" name="lang" data-autosubmit><?php foreach (property_languages($p) as $l): ?><option value="<?= h($l) ?>"<?= $l === lang() ? ' selected' : '' ?> lang="<?= h($l) ?>"><?= h(LANGUAGES[$l]) ?></option><?php endforeach; ?></select><?php endif; ?>
      <?php if (count($cs = property_display_currencies($p)) > 1): ?><label class="sr-only" for="g_cur"><?= $T('Currency') ?></label><select id="g_cur" name="cur" data-autosubmit><?php foreach ($cs as $c): ?><option value="<?= h($c) ?>"<?= $c === $GLOBALS['__display_cur'] ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select><?php endif; ?>
      <noscript><button class="btn sm" type="submit">OK</button></noscript>
    </form>
  </header>
  <?php if (!empty($p['is_demo'])): ?><div class="flash info" role="status"><?= $T('This is a demo. Nothing is booked or charged, and your details are not kept.') ?></div>
  <?php elseif ($p['status'] === 'draft'): ?><div class="flash warn" role="status">Private preview: only your team can see this page. Bookings made here are tests. Choose pay at property or a gateway in test mode, because a live gateway takes real money.</div><?php endif; ?>
<?php };
$GLOBALS['__g_home'] = $url();
$foot = function () use ($p, $T): void { ?>
  <footer class="public-foot"><?= $T('Secure booking with {name}', ['name' => $p['name']]) ?> · powered by <b><?= BRAND ?></b></footer>
<?php layout_end(); };
$steps = function (int $on) use ($T): void {
    echo '<ol class="steps" aria-label="' . $T('Booking steps') . '">';
    foreach (['Dates', 'Rooms', 'Extras', 'Your details', 'Review & pay'] as $i => $s) echo '<li' . ($i < $on ? ' class="done"' : ($i === $on ? ' class="on" aria-current="step"' : '')) . '>' . $T($s) . '</li>';
    echo '</ol>';
};
$hidden = function (array $q): void {
    foreach ($q as $k => $val) {
        if (is_array($val)) { foreach ($val as $i => $vv) echo '<input type="hidden" name="' . h($k) . '[' . (int)$i . ']" value="' . h((string)$vv) . '">'; continue; }
        echo '<input type="hidden" name="' . h($k) . '" value="' . h((string)$val) . '">';
    }
};

if ($sub === 'sitemap.xml') {
    if ($p['status'] !== 'active' || !empty($p['is_demo'])) abort(404);
    throw new Halt(200, sitemap_xml($p), ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
}

// Closed for new online bookings (statement overdue > 30 days and the platform setting is on). Existing guest links keep working.
if (($sub === '' || $sub === 'details' || $sub === 'extras' || str_starts_with($sub, 'rooms/')) && booking_page_suspended($p)) {
    $head($p['name'], ['noindex' => true]); ?>
  <section class="card"><h1 class="g-title"><?= h($p['name']) ?></h1><p><?= $T('Online booking is not available right now. Please contact us directly to book.') ?></p><?php $contact(); ?></section>
<?php
    $foot();
    return;
}

/* ======================= Room type page: /rooms/{slug} ======================= */
if (str_starts_with($sub, 'rooms/')) {
    $rt = row('SELECT * FROM room_types WHERE property_id = ? AND slug = ? AND is_active = 1', [$pid, substr($sub, 6)]);
    if (!$rt) abort(404);
    $rid = (int)$rt['id'];
    $rtE = $rt;
    $rt = tr_row($pid, 'room_type', $rt);
    $ph = rows('SELECT * FROM room_type_photos WHERE property_id = ? AND room_type_id = ? ORDER BY sort_order, id', [$pid, $rid]);
    $ams = array_column(rows('SELECT a.name FROM room_type_amenities r JOIN amenities a ON a.id = r.amenity_id WHERE r.property_id = ? AND r.room_type_id = ? AND a.is_active = 1 ORDER BY a.sort_order', [$pid, $rid]), 'name');
    $title = tr($pid, 'room_type', $rid, 'seo_title', $rtE['seo_title']) ?: $rt['name'] . ' · ' . $p['name'];
    $desc = tr($pid, 'room_type', $rid, 'seo_description', $rtE['seo_description']) ?: ($rt['description'] ?: t('{room} at {name}. Book direct for the best rate.', ['room' => $rt['name'], 'name' => $p['name']]));
    analytics_event('view_item', ['currency' => $cur, 'value' => (float)$rt['base_rate'], 'items' => [['item_id' => (string)$rid, 'item_name' => $rtE['name'], 'price' => (float)$rt['base_rate']]]]);
    $head($title, ['path' => '/rooms/' . $rtE['slug'], 'full_title' => true, 'description' => $desc, 'image' => $ph ? abs_photo_url($p, $ph[0]['path']) : ($photos ? abs_photo_url($p, $photos[0]['path']) : null),
        'jsonld' => room_jsonld($p, $rt, $ph)]); ?>
  <p class="crumbs"><a href="<?= h($url()) ?>"><?= h($p['name']) ?></a> › <?= h($rt['name']) ?></p>
  <?php if ($ph): ?>
    <div class="g-gallery room" data-gallery><?php foreach ($ph as $i => $x): ?><a href="<?= h(photo_url($pid, $x['path'])) ?>" data-lightbox class="<?= $i === 0 ? 'big' : '' ?>"><?= $img($x, $i === 0 ? '(min-width: 900px) 60vw, 100vw' : '(min-width: 900px) 20vw, 50vw', $i > 0, $rt['name']) ?></a><?php endforeach; ?></div>
  <?php endif; ?>
  <div class="g-grid">
    <section class="card g-main">
      <h1 class="g-title"><?= h($rt['name']) ?></h1>
      <p class="muted"><?= $T('Up to {n} guests', ['n' => (int)$rt['max_occupancy']]) ?><?= $rt['bed_config'] ? ' · ' . h($rt['bed_config']) : '' ?><?= $rt['size_sqm'] ? ' · ' . (float)$rt['size_sqm'] . ' m²' : '' ?></p>
      <?php if ($rt['description']): ?><p><?= nl2br(h($rt['description'])) ?></p><?php endif; ?>
      <?php if ($rtE['includes_all_rooms']): ?><p><b><?= $T('The whole property is yours.') ?></b></p><?php endif; ?>
      <?php if ($ams): ?><h2><?= $T('Amenities') ?></h2><ul class="am-list"><?php foreach ($ams as $a): ?><li><?= $T($a) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php if ($v = video_embed_url($rtE['video_url'])): ?><div class="video"><iframe src="<?= h($v) ?>" title="<?= h($rt['name']) ?>" loading="lazy" allow="fullscreen; picture-in-picture" allowfullscreen></iframe></div><?php endif; ?>
    </section>
    <aside class="card g-side">
      <p class="from"><?= $T('from') ?> <b><?= h(money($rt['base_rate'], $cur)) ?></b><?= approx_html($rt['base_rate'], $cur) ?> / <?= $T('night') ?></p>
      <?php $searchForm([]); ?>
    </aside>
  </div>
<?php
    $foot();
    return;
}

/* ======================= Enhance your stay: add-ons and extra beds ======================= */
$typesById = function () use ($pid): array { $t = []; foreach (rows('SELECT * FROM room_types WHERE property_id = ? AND is_active = 1', [$pid]) as $r) $t[(int)$r['id']] = tr_row($pid, 'room_type', $r); return $t; };
$extrasIn = fn(array $in) => ['addons' => addon_selection_from($in), 'beds' => array_filter(array_map('intval', is_array($in['beds'] ?? null) ? $in['beds'] : []), fn($n) => $n > 0)];
$extrasQuery = fn(array $x) => array_filter(['addons' => $x['addons'] ?: null, 'beds' => $x['beds'] ?: null]);
if ($sub === 'extras') {
    [$search, $serr] = validate_search($p, $_GET);
    if ($serr) { flash(implode(' ', array_map('t', $serr)), 'err'); redirect($url()); }
    [$sel, $rooms, $err] = check_selection($p, $search, $_GET['qty'] ?? []);
    if ($err) { flash(t($err), 'err'); redirect($url('', $sq($search))); }
    $types = $typesById();
    $x = $extrasIn($_GET);
    $offer = [];
    foreach (active_addons($pid) as $a) if (!addon_offerable($p, $a, $search['check_in'], array_keys($sel), true, count(date_range($search['check_in'], $search['check_out'])))) $offer[] = tr_row($pid, 'addon', $a);
    $bedTypes = array_filter(array_keys($sel), fn($id) => (int)$types[$id]['extra_bed_max'] > 0 && $types[$id]['extra_bed_rate'] !== null);
    $next = $url('/details', $sq($search) + ['qty' => $sel]);
    if (!$offer && !$bedTypes) redirect($next);
    $guests = $search['adults'] + $search['children'] - (int)($search['infants_in_children'] ?? 0);
    $head(t('Enhance your stay'), ['noindex' => true]);
    $steps(2); ?>
  <form method="get" action="<?= h($url('/details')) ?>" class="card form g-main">
    <?php $hidden($sq($search)); foreach ($sel as $rid => $q): ?><input type="hidden" name="qty[<?= (int)$rid ?>]" value="<?= (int)$q ?>"><?php endforeach; ?>
    <h1 class="g-title"><?= $T('Enhance your stay') ?></h1>
    <p class="muted"><?= $T('All optional. You can also ask us for these later.') ?></p>
    <?php foreach ($bedTypes as $rid): $max = (int)$types[$rid]['extra_bed_max'] * $sel[$rid]; ?>
      <div class="addon-card"><div><b><?= $T('Extra bed') ?> · <?= h($types[$rid]['name']) ?></b><small><?= h(money($types[$rid]['extra_bed_rate'], $cur)) ?><?= approx_html($types[$rid]['extra_bed_rate'], $cur) ?> / <?= $T('night') ?></small></div>
        <label class="sr-only" for="bed<?= (int)$rid ?>"><?= $T('Extra beds') ?></label><select id="bed<?= (int)$rid ?>" name="beds[<?= (int)$rid ?>]"><?php for ($i = 0; $i <= $max; $i++): ?><option<?= (int)($x['beds'][$rid] ?? 0) === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select></div>
    <?php endforeach; ?>
    <?php $groups = feature_on('experiences', $pid) ? addons_by_category($offer) : ['extra' => $offer]; foreach ($groups as $cat => $group): if (count($groups) > 1): ?><h2 class="addon-group"><?= $T(ADDON_CATEGORIES[$cat]) ?></h2><?php endif; foreach ($group as $a): $aid = (int)$a['id']; $cur_qty = (int)($x['addons'][$aid]['qty'] ?? 0); ?>
      <div class="addon-card">
        <?php if ($a['photo_path']): ?><img src="<?= h(photo_url($pid, $a['photo_path'])) ?>" alt="" loading="lazy"><?php endif; ?>
        <div><b><?= h($a['name']) ?></b><small><?= h(money($a['price'], $cur) . addon_price_suffix($a['pricing_type'])) ?><?= approx_html($a['price'], $cur) ?><?= in_array($a['pricing_type'], ['per_guest', 'per_guest_night'], true) ? ' · ' . h(tn($guests, '{n} guest', '{n} guests')) : '' ?></small>
          <?php if ($a['description']): ?><p class="small muted"><?= h($a['description']) ?></p><?php endif; ?>
          <?php foreach (addon_info_fields($a) as $label): ?><label class="small"><?= $T($label) ?> <input type="text" name="addons[<?= $aid ?>][info][<?= h($label) ?>]" value="<?= h($x['addons'][$aid]['info'][$label] ?? '') ?>" maxlength="200"></label><?php endforeach; ?>
        </div>
        <?php if ($a['pricing_type'] === 'per_item'): ?>
          <label class="sr-only" for="ad<?= $aid ?>"><?= $T('Quantity') ?></label><select id="ad<?= $aid ?>" name="addons[<?= $aid ?>][qty]"><?php for ($i = 0; $i <= (int)$a['max_quantity']; $i++): ?><option<?= $cur_qty === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select>
        <?php else: ?>
          <label class="addon-check"><input type="checkbox" name="addons[<?= $aid ?>][qty]" value="1"<?= $cur_qty ? ' checked' : '' ?>> <?= $T('Add') ?></label>
        <?php endif; ?>
      </div>
    <?php endforeach; endforeach; ?>
    <div class="form-actions"><button class="btn accent lg" type="submit"><?= $T('Continue') ?></button> <a class="btn ghost" href="<?= h($next) ?>"><?= $T('Skip') ?></a></div>
  </form>
<?php
    $foot();
    return;
}

/* ======================= Details: guest form and hold ======================= */
if ($sub === 'details') {
    [$search, $serr] = validate_search($p, $_GET);
    if ($serr) { flash(implode(' ', array_map('t', $serr)), 'err'); redirect($url()); }
    [$sel, $rooms, $err] = check_selection($p, $search, $_GET['qty'] ?? []);
    if ($err) { flash(t($err), 'err'); redirect($url('', $sq($search))); }
    $x = $extrasIn($_GET);
    $back = $url('/extras', $sq($search) + ['qty' => $sel] + $extrasQuery($x));
    try { $rooms = room_extras($rooms, $search, $sel, $typesById(), $x['beds']); } catch (HoldConflict $e) { flash(t($e->getMessage()), 'err'); redirect($back); }
    if (!is_post()) funnel_count($p, 'details');
    $price = price_booking($p, $search['check_in'], $search['check_out'], $rooms, ['addons' => $x['addons'],
        'guests' => array_sum(array_map(fn($r) => $r['adults'] + $r['children'], $rooms))]);
    if ($price['addon_errors']) { flash(implode(' ', $price['addon_errors']), 'err'); redirect($back); }
    $self = $url('/details', $sq($search) + ['qty' => $sel] + $extrasQuery($x));

    $v = ['dial' => '94', 'country' => 'Sri Lanka'];
    $errors = [];
    if (is_post()) {
        check_csrf();
        $v = array_map(fn($x) => is_string($x) ? trim($x) : '', array_intersect_key($_POST, array_flip(['name', 'email', 'dial', 'phone', 'country', 'special_requests', 'accept', 'remind'])));
        if (mb_strlen($v['name'] ?? '') < 2 || mb_strlen($v['name']) > 150) $errors['name'] = t('Enter your full name.');
        if (!filter_var($v['email'] ?? '', FILTER_VALIDATE_EMAIL) || mb_strlen($v['email']) > 190) $errors['email'] = t('Enter a valid email address. Your confirmation goes here.');
        $dial = preg_replace('/\D/', '', $v['dial'] ?? '');
        $num = preg_replace('/\D/', '', $v['phone'] ?? '');
        if ($dial === '' || strlen($dial) > 4) $errors['phone'] = t('Choose your country code.');
        elseif (strlen($num) < 6 || strlen($dial . $num) > 15) $errors['phone'] = t('Enter a valid phone number.');
        if (!isset(COUNTRIES[$v['country'] ?? ''])) $errors['country'] = t('Choose your country.');
        if (mb_strlen($v['special_requests'] ?? '') > 2000) $errors['special_requests'] = t('Keep requests under 2000 characters.');
        if (($v['accept'] ?? '') !== '1') $errors['accept'] = t('Please accept the terms and cancellation policy.');
        if (!$errors) {
            try {
                $b = create_hold($p, $search, $sel, !empty($p['is_demo']) ? demo_guest() : ['name' => $v['name'], 'email' => mb_strtolower($v['email']), 'phone' => '+' . $dial . ' ' . ltrim($num, '0'),
                    'country' => $v['country'], 'special_requests' => ($v['special_requests'] ?? '') ?: null], 'website', ['addons' => $x['addons'], 'beds' => $x['beds'], 'visitor' => client_ip(), 'is_test' => $p['status'] === 'draft']);
                if (!$b['is_test']) funnel_count($p, 'holds');
                if (($v['remind'] ?? '') === '1' && feature_on('checkout_recovery', $pid)) q('UPDATE bookings SET recovery_consent = 1 WHERE id = ? AND property_id = ?', [$b['id'], $pid]);
                redirect($url('/review/' . $b['manage_token']));
            } catch (HoldConflict $e) {
                flash(t($e->getMessage()), 'err');
                redirect($url('', $sq($search)));
            }
        }
    }

    analytics_event('begin_checkout', ['currency' => $cur, 'value' => (float)$price['total'], 'items' => array_map(fn($r) => ['item_id' => (string)$r['room_type_id'], 'item_name' => $r['name'], 'price' => (float)$r['line_total']], $price['rooms'])]);
    $head(t('Your details'), ['noindex' => true]);
    $steps(3); ?>
  <div class="g-grid">
    <form method="post" action="<?= h($self) ?>" class="card form g-main" novalidate>
      <?= csrf_field() ?>
      <h1 class="g-title"><?= $T('Your details') ?></h1>
      <?php if ($errors): ?><div class="flash err" role="alert"><?= $T('Please check the highlighted fields.') ?></div><?php endif; ?>
      <?= field('name', ['label' => t('Full name'), 'required' => true, 'maxlen' => 150, 'autocomplete' => 'name'], $v['name'] ?? '', $errors['name'] ?? null) ?>
      <?= field('email', ['label' => t('Email'), 'type' => 'email', 'required' => true, 'maxlen' => 190], $v['email'] ?? '', $errors['email'] ?? null) ?>
      <div class="field<?= isset($errors['phone']) ? ' has-error' : '' ?>"><label for="f_phone"><?= $T('Phone (WhatsApp if you have it)') ?></label>
        <div class="phone-row">
          <label class="sr-only" for="f_dial"><?= $T('Country code') ?></label>
          <select id="f_dial" name="dial"><?php $seen = []; foreach (COUNTRIES as $c => $d): if ($d === '' || isset($seen[$d])) continue; $seen[$d] = 1; ?><option value="<?= h($d) ?>"<?= ($v['dial'] ?? '') === $d ? ' selected' : '' ?>>+<?= h($d) ?> <?= h($c) ?></option><?php endforeach; ?></select>
          <input type="tel" id="f_phone" name="phone" value="<?= h($v['phone'] ?? '') ?>" inputmode="tel" autocomplete="tel-national" placeholder="77 123 4567" required>
        </div><?php if (isset($errors['phone'])): ?><small class="error"><?= h($errors['phone']) ?></small><?php endif; ?></div>
      <?= field('country', ['label' => t('Country of residence'), 'type' => 'select', 'required' => true, 'options' => array_combine(array_keys(COUNTRIES), array_keys(COUNTRIES))], $v['country'] ?? '', $errors['country'] ?? null) ?>
      <?= field('special_requests', ['label' => t('Special requests'), 'type' => 'textarea', 'rows' => 3, 'maxlen' => 2000, 'placeholder' => t('Arrival time, dietary needs, celebrations…')], $v['special_requests'] ?? '', $errors['special_requests'] ?? null) ?>
      <?php if ($pT['cancellation_policy'] || $pT['terms']): ?>
        <details class="policy"><summary><?= $T('Cancellation policy & terms') ?></summary>
          <?php if ($pT['cancellation_policy']): ?><h3><?= $T('Cancellation policy') ?></h3><p><?= nl2br(h($pT['cancellation_policy'])) ?></p><?php endif; ?>
          <?php if ($pT['terms']): ?><h3><?= $T('Terms') ?></h3><p><?= nl2br(h($pT['terms'])) ?></p><?php endif; ?>
        </details>
      <?php endif; ?>
      <div class="field check<?= isset($errors['accept']) ? ' has-error' : '' ?>"><label><input type="checkbox" name="accept" value="1"<?= ($v['accept'] ?? '') === '1' ? ' checked' : '' ?>> <?= $T('I accept the terms and the cancellation policy') ?></label>
        <?php if (isset($errors['accept'])): ?><small class="error"><?= h($errors['accept']) ?></small><?php endif; ?></div>
      <?php if (feature_on('checkout_recovery', $pid) && empty($p['is_demo'])): ?><div class="field check"><label><input type="checkbox" name="remind" value="1"<?= ($v['remind'] ?? '') === '1' ? ' checked' : '' ?>> <?= $T('If I don\'t finish, email me once with a link back to this stay.') ?></label></div><?php endif; ?>
      <div class="form-actions"><button class="btn accent lg" type="submit"><?= $T('Continue to review') ?></button></div>
      <p class="muted small"><?= $T('We hold your rooms for {n} minutes once you continue.', ['n' => HOLD_MINUTES]) ?></p>
    </form>
    <aside class="card g-side">
      <h2><?= $T('Your stay') ?></h2>
      <p class="stay-dates"><b><?= h(ldate($search['check_in'], true)) ?></b> → <b><?= h(ldate($search['check_out'], true)) ?></b><br><span class="muted"><?= h(tn($search['nights'], '{n} night', '{n} nights') . ' · ' . tn($search['adults'], '{n} adult', '{n} adults') . ($search['children'] ? ' · ' . tn($search['children'], '{n} child', '{n} children') : '')) ?></span></p>
      <?= price_breakdown_html($price) ?>
      <p><a href="<?= h($url('', $sq($search))) ?>"><?= $T('Change rooms') ?></a> · <a href="<?= h($back) ?>"><?= $T('Change extras') ?></a></p>
    </aside>
  </div>
<?php
    $foot();
    return;
}

/* ======================= Enquiries, quotes, unsubscribe ======================= */

if ($sub === 'enquiry') {
    if (!is_post() || !feature_on('enquiries', $pid) || !empty($p['is_demo'])) abort(404);
    check_csrf();
    [$id, $errors] = create_enquiry($p, $_POST, client_ip());
    if ($errors) {
        $_SESSION['enquiry_form'] = ['v' => array_map(fn($x) => is_string($x) ? mb_substr($x, 0, 2000) : '', array_intersect_key($_POST, array_flip(['name', 'email', 'phone', 'check_in', 'check_out', 'adults', 'children', 'message']))), 'e' => $errors];
        flash(t('Please check the highlighted fields.'), 'err');
    } else flash(t('Thank you. We will reply by email soon.'));
    redirect($url() . '#enquiry');
}

if (preg_match('#^quote/([a-f0-9]{48})$#', $sub, $mm)) {
    $qt = row('SELECT * FROM quotes WHERE token = ? AND property_id = ?', [$mm[1], $pid]);
    if (!$qt || !feature_on('enquiries', $pid)) abort(404);
    if (is_post()) {
        check_csrf();
        if (post('accept') !== '1') flash(t('Please accept the terms and cancellation policy.'), 'err');
        else {
            try {
                $b = accept_quote($p, $qt);
                redirect($url('/review/' . $b['manage_token']));
            } catch (HoldConflict $e) { flash(t($e->getMessage()) . ' ' . t('Please contact us.'), 'err'); }
        }
        redirect($url('/quote/' . $qt['token']));
    }
    $open = quote_is_open($qt) || ($qt['status'] === 'accepted' && $qt['expires_at'] > now());
    $head(t('Your quote'), ['noindex' => true]); ?>
  <div class="g-grid"><section class="card g-main">
    <h1 class="g-title"><?= $T('Your quote') ?></h1>
    <p class="stay-dates"><b><?= h(ldate($qt['check_in'], true)) ?></b> → <b><?= h(ldate($qt['check_out'], true)) ?></b><br><span class="muted"><?= h(tn((int)$qt['adults'], '{n} adult', '{n} adults') . ($qt['children'] ? ' · ' . tn((int)$qt['children'], '{n} child', '{n} children') : '')) ?> · <?= h(quote_rooms_text($pid, $qt)) ?></span></p>
    <p class="total"><b><?= h(money($qt['total'], $qt['currency'])) ?></b> <small><?= $T('in total') ?></small></p>
    <?php if ($qt['note']): ?><p><?= nl2br(h($qt['note'])) ?></p><?php endif; ?>
    <?php if ($open): ?>
      <p class="muted small"><?= $T('This price is valid until {date}. The rooms are not reserved until you book, so availability is checked when you continue.', ['date' => ldate(substr($qt['expires_at'], 0, 10), true)]) ?></p>
      <form method="post" action="<?= h($url('/quote/' . $qt['token'])) ?>" class="form"><?= csrf_field() ?>
        <?php if ($pT['cancellation_policy']): ?><details class="policy"><summary><?= $T('Cancellation policy') ?></summary><p><?= nl2br(h($pT['cancellation_policy'])) ?></p></details><?php endif; ?>
        <div class="field check"><label><input type="checkbox" name="accept" value="1"> <?= $T('I accept the terms and the cancellation policy') ?></label></div>
        <button class="btn accent lg" type="submit"><?= $T('Book at this price') ?></button></form>
    <?php else: ?><div class="flash info"><?= $T('This quote has ended. Please contact us for a new one.') ?></div><?php $contact(); ?><?php endif; ?>
  </section></div>
<?php
    $foot();
    return;
}

if (preg_match('#^thanks/([a-f0-9]{48})$#', $sub, $mm)) {
    $b = row('SELECT * FROM bookings WHERE property_id = ? AND manage_token = ?', [$pid, $mm[1]]);
    $to = $b ? review_click($p, $b) : null;
    if (!$to) abort(404);
    set_header('X-Robots-Tag', 'noindex');
    set_header('Referrer-Policy', 'no-referrer');
    redirect($to);
}

if (preg_match('#^unsubscribe/([a-f0-9]{48})$#', $sub, $mm)) {
    $g = row('SELECT * FROM guests WHERE unsub_token = ? AND property_id = ?', [$mm[1], $pid]);
    if (!$g) abort(404);
    if (is_post()) {
        check_csrf();
        q('UPDATE guests SET unsubscribed_at = COALESCE(unsubscribed_at, ?) WHERE id = ? AND property_id = ?', [now(), $g['id'], $pid]);
        flash(t('Done. You won\'t get these emails from us any more.'));
        redirect($url('/unsubscribe/' . $g['unsub_token']));
    }
    $head(t('Email preferences'), ['noindex' => true]); ?>
  <section class="card narrow"><h1 class="g-title"><?= $T('Email preferences') ?></h1>
    <?php if ($g['unsubscribed_at']): ?><p><?= $T('You won\'t get thank-you emails from us any more. Emails about your bookings still come.') ?></p>
    <?php else: ?><p><?= $T('Stop thank-you emails after your stays? Emails about your bookings will still come.') ?></p>
      <form method="post" action="<?= h($url('/unsubscribe/' . $g['unsub_token'])) ?>"><?= csrf_field() ?><button class="btn accent" type="submit"><?= $T('Stop these emails') ?></button></form><?php endif; ?>
  </section>
<?php
    $foot();
    return;
}

/* ======================= Review & pay, payment return, status, cancel, manage ======================= */
if (preg_match('#^(review|payment|status|cancel|manage)/([a-f0-9]{48})(/voucher)?$#', $sub, $mm)) {
    [, $step, $token] = $mm;
    $b = row('SELECT * FROM bookings WHERE property_id = ? AND manage_token = ?', [$pid, $token]);
    if (!$b) abort(404);
    $tok = fn(string $s) => $url('/' . $s . '/' . $token);
    $pb = json_decode((string)$b['price_breakdown'], true) ?: null;
    $left = $b['hold_expires_at'] ? strtotime($b['hold_expires_at']) - time() : 0;
    $live = $b['status'] === 'pending' && $b['payment_status'] === 'unpaid' && !$b['awaiting_approval'] && $left > 0;
    $again = $url('', ['check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'adults' => $b['adults'], 'children' => $b['children']]);
    $gws = checkout_gateways($p, $b);
    if ($step === 'payment' && $b['payment_method'] === 'payments_lk' && $b['payment_status'] === 'unpaid' && is_string($_GET['checkout'] ?? null)) {
        $b = check_payments_lk_return($b, $p, $_GET['checkout']);
    }
    $final = in_array($b['status'], ['confirmed', 'checked_in', 'checked_out', 'cancelled', 'expired', 'no_show', 'payment_conflict'], true) || $b['awaiting_approval'];

    // Status JSON for the return page (never changes anything).
    if ($step === 'status') {
        set_header('Content-Type', 'application/json');
        set_header('Cache-Control', 'no-store');
        set_header('X-Robots-Tag', 'noindex');
        echo e_json(['status' => $b['status'], 'label' => booking_status_label($b), 'final' => (bool)$final]);
        return;
    }
    if ($step === 'manage' && isset($mm[3])) {
        if (!in_array($b['status'], ['confirmed', 'checked_in', 'checked_out'], true)) abort(404);
        set_header('Content-Type', 'application/pdf');
        set_header('Content-Disposition', 'inline; filename="voucher-' . $b['reference'] . '.pdf"');
        set_header('X-Robots-Tag', 'noindex');
        echo with_lang(in_array(lang(), ['de', 'fr'], true) ? lang() : 'en', fn() => booking_voucher_pdf($b, $p));
        return;
    }
    // PayHere cancel_url: the guest gave up, so the hold is released now.
    if ($step === 'cancel') {
        if ($b['status'] === 'pending' && $b['payment_status'] === 'unpaid' && !$b['awaiting_approval']) {
            $b = release_booking($b, 'expired');
            log_activity('payment.cancelled_by_guest', ['property_id' => $pid, 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference']]]);
        }
        flash(t('Payment cancelled. Your rooms were released.'), 'err');
        redirect($again);
    }
    if ($step === 'review' && is_post() && isset($_POST['promo_code'])) {
        if (!$live) { flash(t('This hold has ended. Please search again.'), 'err'); redirect($tok('review')); }
        [$b, $perr, $note] = apply_promo_code($b, isset($_POST['remove']) ? '' : mb_substr((string)$_POST['promo_code'], 0, 40));
        if ($perr) flash(t($perr), 'err');
        elseif ($note) flash(t($note));
        elseif (!isset($_POST['remove'])) flash(t('Code applied.'));
        redirect($tok('review'));
    }
    if ($step === 'review' && is_post()) {
        $provider = (string)($_POST['gateway'] ?? '');
        if (!$live) { flash(t('This hold has ended. Please search again.'), 'err'); redirect($tok('review')); }
        if (!isset($gws[$provider])) { flash(t('Choose how you would like to pay.'), 'err'); redirect($tok('review')); }
        if ($provider === 'payhere') {
            $g = gateway_for($p, 'payhere', ['return' => guest_url($p, '/payment/' . $token), 'cancel' => guest_url($p, '/cancel/' . $token), 'notify' => app_url('/payments/payhere/notify')]);
            $co = $g->createCheckout($b, $b['deposit_due']);
            update_where('bookings', ['payment_method' => 'payhere', 'updated_at' => now()], 'id = ? AND property_id = ?', [$b['id'], $pid]);
            log_activity('payment.checkout_started', ['property_id' => $pid, 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'provider' => 'payhere', 'amount' => $b['deposit_due']]]);
            $head(t('Redirecting to payment'), ['noindex' => true]); ?>
  <section class="card g-main narrow">
    <h1 class="g-title"><?= $T('Taking you to PayHere…') ?></h1>
    <p><?= $T('You will pay {amount} on PayHere\'s secure page.', ['amount' => money($b['deposit_due'], $b['currency'])]) ?></p>
    <?php if ($embed): ?><p class="muted"><?= $T('The secure payment page opens in this window, outside the booking box.') ?></p><?php endif; ?>
    <form method="post" action="<?= h($co['url']) ?>"<?= $embed ? ' target="_top"' : ' data-autosubmit' ?>>
      <?php foreach ($co['fields'] as $k => $val): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$val) ?>"><?php endforeach; ?>
      <button class="btn accent lg" type="submit"><?= $T('Continue to PayHere') ?></button>
    </form>
  </section>
<?php       $foot();
            return;
        }
        if ($provider === 'payments_lk') {
            try {
                $co = gateway_for($p, 'payments_lk', ['return' => guest_url($p, '/payment/' . $token), 'cancel' => guest_url($p, '/cancel/' . $token)])->createCheckout($b, $b['deposit_due']);
            } catch (Throwable $e) {
                log_activity('payment.checkout_failed', ['property_id' => $pid, 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'provider' => $provider, 'error' => mb_substr($e->getMessage(), 0, 200)]]);
                flash(t('This payment method isn\'t working right now. Please try again or contact us.'), 'err');
                redirect($tok('review'));
            }
            update_where('bookings', ['payment_method' => $provider, 'updated_at' => now()], 'id = ? AND property_id = ?', [$b['id'], $pid]);
            log_activity('payment.checkout_started', ['property_id' => $pid, 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'provider' => $provider, 'amount' => $b['deposit_due']]]);
            if (!$embed) throw new Halt(303, '', ['Location' => $co['url']]);
            // Inside the pop-up: payment pages refuse to be framed, so the guest continues in the full window.
            $head(t('Redirecting to payment'), ['noindex' => true]); ?>
  <section class="card g-main narrow">
    <h1 class="g-title"><?= $T('Continue to secure payment') ?></h1>
    <p><?= $T('The secure payment page opens in this window, outside the booking box.') ?></p>
    <a class="btn accent lg" href="<?= h($co['url']) ?>" target="_top" rel="noopener"><?= $T('Continue to payment') ?></a>
  </section>
<?php       $foot();
            return;
        }
        if (!choose_manual_payment($b, $provider)) { flash(t('Sorry, these rooms are no longer free. Please search again.'), 'err'); redirect($again); }
        redirect($tok('manage'));
    }
    if ($step === 'manage' && is_post()) {
        if (($_POST['action'] ?? '') === 'change') {
            [$rid, $cerr] = create_change_request($p, $b, $_POST);
            $rid ? flash(t('Thank you. We will check and answer by email. Your booking stays as it is until then.')) : flash(implode(' ', array_map('t', $cerr)), 'err');
            redirect($tok('manage'));
        }
        if (($_POST['action'] ?? '') === 'extra') {
            [$oid, $oerr] = request_addon_order($p, $b, (int)($_POST['addon_id'] ?? 0), $_POST);
            $oid ? flash(t('Thank you. We will add it to your booking and confirm by email. You pay for it with the rest of your stay.')) : flash(t($oerr), 'err');
            redirect($tok('manage'));
        }
        if (($_POST['action'] ?? '') === 'slip') {
            [$sid, $serr2] = store_payment_slip($p, $b, $_FILES['slip'] ?? [], $_POST['amount'] ?? null, $_POST['note'] ?? null);
            $sid ? flash(t('Thank you. We will check our bank account and confirm your payment by email.')) : flash(t($serr2), 'err');
            redirect($tok('manage'));
        }
        if (($_POST['action'] ?? '') === 'checkin') {
            $rerr = save_registration($p, $b, $_POST);
            $rerr ? flash(implode(' ', array_map('t', $rerr)), 'err') : flash(t('Thank you, your online check-in is saved. You can change it until your arrival day.'));
            redirect($tok('manage'));
        }
        if (($_POST['action'] ?? '') === 'cancel' && guest_can_cancel($b, $p)) {
            cancel_booking($b, 'guest', trim((string)($_POST['reason'] ?? '')) ?: null);
            flash(t('Your booking was cancelled. Any refund is arranged by the property.'));
        }
        redirect($tok('manage'));
    }

    // Analytics: the purchase event fires on the first guest page view after the booking is confirmed (once per booking).
    if (in_array($step, ['manage', 'payment'], true) && claim_purchase_event($b)) {
        analytics_event('purchase', ['transaction_id' => $b['reference'], 'value' => (float)$b['total'], 'currency' => $b['currency']]);
    }
    if ($step === 'review' && $live) analytics_event('add_payment_info', ['currency' => $b['currency'], 'value' => (float)$b['total']]);

    $facts = function () use ($b, $p, $T): void { ?>
      <dl class="facts">
        <div><dt><?= $T('Guest') ?></dt><dd><?= h($b['guest_name']) ?><br><span class="muted small"><?= h($b['guest_email']) ?> · <?= h($b['guest_phone']) ?></span></dd></div>
        <div><dt><?= $T('Check-in') ?></dt><dd><?= h(ldate($b['check_in'], true)) ?><br><span class="muted small"><?= $T('from') ?> <?= h(substr($p['check_in_time'], 0, 5)) ?></span></dd></div>
        <div><dt><?= $T('Check-out') ?></dt><dd><?= h(ldate($b['check_out'], true)) ?><br><span class="muted small"><?= $T('by') ?> <?= h(substr($p['check_out_time'], 0, 5)) ?></span></dd></div>
        <div><dt><?= $T('Guests') ?></dt><dd><?= h(tn((int)$b['adults'], '{n} adult', '{n} adults') . ($b['children'] ? ', ' . tn((int)$b['children'], '{n} child', '{n} children') : '')) ?></dd></div>
        <div><dt><?= $T('Paid') ?></dt><dd><?= $T('{paid} of {total}', ['paid' => money($b['amount_paid'], $b['currency']), 'total' => money($b['total'], $b['currency'])]) ?></dd></div>
      </dl>
      <?php if ($b['special_requests']): ?><p class="small"><b><?= $T('Requests') ?>:</b> <?= nl2br(h($b['special_requests'])) ?></p><?php endif;
    };
    $side = '<aside class="card g-side"><h2>' . $T('Price') . '</h2>' . ($pb ? price_breakdown_html($pb) : '<p>' . h(money($b['total'], $b['currency'])) . '</p>') . '</aside>';

    if ($step === 'payment') {
        $head(t('Payment'), ['noindex' => true]); ?>
  <div class="g-grid">
    <section class="card g-main" data-poll="<?= h($tok('status')) ?>" data-poll-done="<?= h($tok('manage')) ?>">
      <p class="eyebrow"><?= $T('Booking {ref}', ['ref' => $b['reference']]) ?></p>
      <?php if ($final): ?>
        <h1 class="g-title"><?= h(booking_status_label($b)) ?></h1>
        <p><a class="btn accent" href="<?= h($tok('manage')) ?>"><?= $T('View your booking') ?></a></p>
      <?php else: ?>
        <h1 class="g-title"><?= $T('Checking your payment…') ?></h1>
        <p data-poll-text><?= $T('We are waiting for {name} to confirm your payment. This page updates by itself.', ['name' => PAYMENT_GATEWAYS[$b['payment_method']]['name'] ?? 'PayHere']) ?></p>
        <p class="muted small"><?= $T('If nothing changes in a few minutes, you will get an email, or contact us with your reference.') ?></p>
      <?php endif; ?>
      <?php $contact(); ?>
    </section>
    <?= $side ?>
  </div>
<?php   $foot();
        return;
    }

    if ($step === 'manage') {
        $head(t('Your booking'), ['noindex' => true]); ?>
  <div class="g-grid">
    <section class="card g-main">
      <p class="eyebrow"><?= $T('Booking {ref}', ['ref' => $b['reference']]) ?></p>
      <h1 class="g-title"><?= h(booking_status_label($b)) ?></h1>
      <?php if ($b['awaiting_approval']): ?><p><?= $T('Your dates are reserved. {name} will confirm your booking shortly.', ['name' => $p['name']]) ?></p><?php endif; ?>
      <?php if ($b['status'] === 'payment_conflict'): ?><p><?= $T('We received your payment but need to confirm your rooms by hand. We will contact you shortly.') ?></p><?php endif; ?>
      <?php $facts(); ?>
      <div class="public-actions">
        <?php if (in_array($b['status'], ['confirmed', 'checked_in', 'checked_out'], true)): ?><a class="btn accent" href="<?= h($tok('manage') . '/voucher') ?>"><?= $T('Download voucher (PDF)') ?></a><?php endif; ?>
        <?php if (review_can_ask($p, $b)): ?><a class="btn" href="<?= h(review_link($p, $b)) ?>" rel="noopener"><?= $T('Leave a review') ?></a><?php endif; ?>
      </div>
      <?php if (slip_upload_open($p, $b)): $slipsSent = (int)val('SELECT COUNT(*) FROM payment_slips WHERE property_id = ? AND booking_id = ?', [$pid, $b['id']]); ?>
        <details class="policy"<?= $slipsSent ? '' : ' open' ?>><summary><?= $slipsSent ? $T('Bank slip sent ({n}). Send another', ['n' => $slipsSent]) : $T('Paid by bank transfer? Send us your slip') ?></summary>
          <form method="post" action="<?= h($tok('manage')) ?>" enctype="multipart/form-data" class="form"><?= csrf_field() ?><input type="hidden" name="action" value="slip">
            <p class="small muted"><?= $T('Pay into {name}\'s own bank account, then upload a photo or PDF of the slip. Your payment counts once {name} sees it in their account.', ['name' => $p['name']]) ?></p>
            <div class="field"><label for="slip_file"><?= $T('Slip (photo or PDF, up to 5 MB)') ?></label><input id="slip_file" type="file" name="slip" accept="image/jpeg,image/png,image/webp,application/pdf" required></div>
            <div class="grid-2"><div class="field"><label for="slip_amount"><?= $T('Amount sent ({cur})', ['cur' => $b['currency']]) ?></label><input id="slip_amount" name="amount" inputmode="decimal" maxlength="14"></div>
              <div class="field"><label for="slip_note"><?= $T('Note (optional)') ?></label><input id="slip_note" name="note" maxlength="255"></div></div>
            <button class="btn accent" type="submit"><?= $T('Send slip') ?></button></form></details>
      <?php endif; ?>
      <?php if (checkin_open($p, $b)): $reg = booking_registration($b); $nGuests = min(20, (int)$b['adults'] + (int)$b['children']); ?>
        <details class="policy"<?= $reg ? '' : ' open' ?>><summary><?= $reg ? $T('Online check-in: done (arriving about {t})', ['t' => substr($reg['arrival_time'], 0, 5)]) : $T('Check in online') ?></summary>
          <p class="small"><?= $T('Tell us when you expect to arrive and who is staying. We do not ask for passports or ID here.') ?></p>
          <form method="post" action="<?= h($tok('manage')) ?>" class="form"><?= csrf_field() ?><input type="hidden" name="action" value="checkin">
            <?= field('arrival_time', ['label' => t('Arrival time'), 'type' => 'time', 'required' => true], $reg ? substr($reg['arrival_time'], 0, 5) : '') ?>
            <?php for ($i = 0; $i < $nGuests; $i++): ?><div class="field"><label for="gn<?= $i ?>"><?= $i === 0 ? $T('Main guest full name') : ($i >= (int)$b['adults'] ? $T('Child {n} name', ['n' => $i - (int)$b['adults'] + 1]) : $T('Guest {n} full name', ['n' => $i + 1])) ?></label><input id="gn<?= $i ?>" name="names[<?= $i ?>]" maxlength="120" value="<?= h($reg['guests'][$i]['full_name'] ?? ($i === 0 ? $b['guest_name'] : '')) ?>"<?= $i === 0 ? ' required' : '' ?>></div><?php endfor; ?>
            <?= field('note', ['label' => t('Anything we should know? (optional)'), 'type' => 'textarea', 'rows' => 2, 'maxlen' => 500], $reg['note'] ?? '') ?>
            <button class="btn accent" type="submit"><?= $reg ? $T('Update check-in') : $T('Send check-in') ?></button></form>
        </details>
      <?php endif; ?>
      <?php if ($extras = upsell_offers($p, $b)): ?>
        <details class="policy"><summary><?= $T('Add extras to your stay') ?></summary>
          <p class="small"><?= $T('Ask for an extra and we will add it to your booking. Nothing is charged now.') ?></p>
          <?php foreach ($extras as $a): $aT = tr_row($pid, 'addon', $a); ?>
            <form method="post" action="<?= h($tok('manage')) ?>" class="form"><?= csrf_field() ?><input type="hidden" name="action" value="extra"><input type="hidden" name="addon_id" value="<?= (int)$a['id'] ?>">
              <p><b><?= h($aT['name']) ?></b> — <?= h(money($a['price'], $b['currency'])) ?><?= h(addon_price_suffix($a['pricing_type'])) ?><?php if ($aT['description']): ?><br><span class="small muted"><?= h($aT['description']) ?></span><?php endif; ?></p>
              <?php if ($a['pricing_type'] === 'per_item'): ?><?= field('qty', ['label' => t('Quantity'), 'type' => 'int', 'id' => 'xq' . (int)$a['id']], '1') ?><?php endif; ?>
              <?php foreach (addon_info_fields($a) as $lbl): ?><div class="field"><label><?= h(t($lbl)) ?></label><input name="info[<?= h($lbl) ?>]" maxlength="200" required></div><?php endforeach; ?>
              <button class="btn ghost" type="submit"><?= $T('Ask to add') ?></button></form>
          <?php endforeach; ?>
        </details>
      <?php endif; ?>
      <?php if ($creq = feature_on('guest_change_requests', $pid) ? open_change_request($b) : null): ?>
        <p class="flash info"><?= $T('You asked to change this booking to {in} – {out}. We will answer by email.', ['in' => ldate($creq['check_in'], true), 'out' => ldate($creq['check_out'], true)]) ?></p>
      <?php elseif (guest_change_allowed($p, $b)): ?>
        <details class="policy"><summary><?= $T('Ask to change dates or guests') ?></summary>
          <p class="small"><?= $T('Same rooms, new dates or number of guests. Nothing changes until we confirm, and the price may change.') ?></p>
          <form method="post" action="<?= h($tok('manage')) ?>" class="form"><?= csrf_field() ?><input type="hidden" name="action" value="change">
            <div class="grid-2"><?= field('check_in', ['label' => t('Check-in'), 'type' => 'date', 'required' => true, 'id' => 'ch_in'], $b['check_in']) ?><?= field('check_out', ['label' => t('Check-out'), 'type' => 'date', 'required' => true, 'id' => 'ch_out'], $b['check_out']) ?>
            <?= field('adults', ['label' => t('Adults'), 'type' => 'int', 'required' => true, 'id' => 'ch_ad'], (string)$b['adults']) ?><?= field('children', ['label' => t('Children'), 'type' => 'int', 'id' => 'ch_ch'], (string)$b['children']) ?></div>
            <?= field('message', ['label' => t('Message (optional)'), 'type' => 'textarea', 'rows' => 2, 'maxlen' => 1000, 'id' => 'ch_msg'], '') ?>
            <button class="btn accent" type="submit"><?= $T('Send request') ?></button></form>
        </details>
      <?php endif; ?>
      <?php if (guest_can_cancel($b, $p)): ?>
        <details class="policy"><summary><?= $T('Cancel this booking') ?></summary>
          <?php if ($pT['cancellation_policy']): ?><p class="small"><?= nl2br(h($pT['cancellation_policy'])) ?></p><?php endif; ?>
          <p class="small"><?= $T('Refunds are arranged by the property directly.') ?></p>
          <form method="post" action="<?= h($tok('manage')) ?>" class="form" data-confirm="<?= $T('Cancel this booking? This cannot be undone.') ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
            <?= field('reason', ['label' => t('Reason (optional)'), 'maxlen' => 255], '') ?>
            <button class="btn danger" type="submit"><?= $T('Cancel booking') ?></button>
          </form>
        </details>
      <?php elseif (in_array($b['status'], ['pending', 'confirmed'], true)): ?>
        <p class="small muted"><?= $T('To change or cancel, please contact us.') ?></p>
      <?php endif; ?>
      <?php $contact(); ?>
    </section>
    <?= $side ?>
  </div>
<?php   $foot();
        return;
    }

    // Review & pay
    $head(t('Review your booking'), ['noindex' => true]);
    $steps(4); ?>
  <div class="g-grid">
    <section class="card g-main">
      <p class="eyebrow"><?= $T('Booking {ref}', ['ref' => $b['reference']]) ?></p>
      <?php if ($live): ?>
        <h1 class="g-title"><?= $T('Review & pay') ?></h1>
        <div class="hold-timer" data-countdown="<?= (int)$left ?>" role="timer" aria-live="polite"><?= $T('Your rooms are held for') ?> <b data-countdown-text><?= sprintf('%d:%02d', intdiv($left, 60), $left % 60) ?></b></div>
        <div class="hold-expired" hidden><b><?= $T('Your hold has ended.') ?></b> <?= $T('The rooms may still be free.') ?> <a href="<?= h($again) ?>"><?= $T('Search again') ?></a></div>
      <?php elseif ($final): ?>
        <h1 class="g-title"><?= h(booking_status_label($b)) ?></h1>
        <p><a class="btn" href="<?= h($tok('manage')) ?>"><?= $T('View your booking') ?></a></p>
      <?php else: ?>
        <h1 class="g-title"><?= $T('This hold has ended') ?></h1>
        <p><?= $T('We held your rooms for {n} minutes. They may still be free.', ['n' => HOLD_MINUTES]) ?></p>
        <p><a class="btn accent" href="<?= h($again) ?>"><?= $T('Search the same dates again') ?></a></p>
      <?php endif; ?>
      <?php $facts(); ?>
      <?php if ($live): ?>
        <form method="post" action="<?= h($tok('review')) ?>" class="promo-form">
          <?= csrf_field() ?>
          <label for="promo"><?= $T('Promo code') ?></label>
          <div class="inline-form"><input id="promo" name="promo_code" value="<?= h($b['promo_code'] ?? '') ?>" maxlength="40" autocomplete="off" autocapitalize="characters">
            <button class="btn" type="submit"><?= $T('Apply') ?></button><?php if ($b['promo_code']): ?><button class="btn ghost" type="submit" name="remove" value="1"><?= $T('Remove') ?></button><?php endif; ?></div>
        </form>
        <div class="pay-box">
          <h2><?= $T('Payment') ?></h2>
          <?php if ($gws): ?>
            <form method="post" action="<?= h($tok('review')) ?>" class="form">
              <?= csrf_field() ?>
              <fieldset class="gw-list"><legend class="sr-only"><?= $T('How would you like to pay?') ?></legend>
              <?php $first = true; foreach ($gws as $prov => $name):
                  $note = empty(PAYMENT_GATEWAYS[$prov]['manual']) ? t('Pay {now} now by card', ['now' => money($b['deposit_due'], $b['currency'])]) . (to_cents($b['balance_due']) > 0 ? ', ' . t('{rest} at the property', ['rest' => money($b['balance_due'], $b['currency'])]) : '')
                      : ((gateway_config(property_gateways($pid)[$prov])['instructions'] ?? '') ?: ($prov === 'pay_at_property' ? t('Pay the full amount when you arrive.') : t('Pay by bank transfer; the property sends the details.'))); ?>
                <label class="gw-opt"><input type="radio" name="gateway" value="<?= h($prov) ?>"<?= $first ? ' checked' : '' ?>> <span><b><?= $T($name) ?></b><small><?= h($note) ?></small></span></label>
              <?php $first = false; endforeach; ?>
              </fieldset>
              <?php if ($b['currency'] !== $GLOBALS['__display_cur']): ?><p class="muted small"><?= $T('You\'ll be charged in {cur}.', ['cur' => $b['currency']]) ?></p><?php endif; ?>
              <button class="btn accent lg" type="submit"><?= $T('Confirm and pay') ?></button>
            </form>
          <?php else: ?>
            <p><?= $T('Online booking isn\'t available for this property yet. Contact us with your reference {ref} to confirm.', ['ref' => $b['reference']]) ?></p>
          <?php endif; ?>
          <?php if (!$gws): $contact(); endif; ?>
        </div>
      <?php endif; ?>
    </section>
    <?= $side ?>
  </div>
<?php
    $foot();
    return;
}

/* ======================= Landing page, search & results ======================= */
$hasSearch = isset($_GET['check_in']) || isset($_GET['check_out']);
[$search, $serr] = $hasSearch ? validate_search($p, $_GET) : [null, []];
$needAges = $search && $search['query']['children'] > 0 && $search['ages'] === null;
$results = $search && !$needAges ? search_results($p, $search) : [];
if ($results && !is_post()) {
    funnel_count($p, 'searches');
    if (array_filter($results, fn($r) => $r['available'])) funnel_count($p, 'results');
}
$v = $search ?? ['check_in' => query('check_in'), 'check_out' => query('check_out'), 'adults' => query('adults', '2'), 'children' => query('children', '0')];
$where = trim($p['city'] . ', ' . $p['district'], ', ');
$tagline = t(PROPERTY_TYPES[$p['type']]) . ($where !== '' ? ' · ' . $where : '');

if (!$hasSearch) {
    $types = array_map(fn($r) => tr_row($pid, 'room_type', $r), rows("SELECT * FROM room_types WHERE property_id = ? AND is_active = 1 ORDER BY sort_order, id", [$pid]));
    $cover = [];
    foreach (rows('SELECT room_type_id, path, thumb_path, alt FROM room_type_photos WHERE property_id = ? ORDER BY sort_order, id', [$pid]) as $r) $cover[(int)$r['room_type_id']] ??= $r;
    $amenities = property_amenity_names($pid);
    $title = tr($pid, 'property', $pid, 'seo_title', $p['seo_title']) ?: $p['name'] . ' · ' . t('Book direct');
    $desc = tr($pid, 'property', $pid, 'seo_description', $p['seo_description']) ?: ($pT['description'] ?: $p['name'] . ' — ' . $tagline);
    $head($title, ['path' => '/', 'full_title' => true, 'description' => $desc, 'image' => $photos ? abs_photo_url($p, $photos[0]['path']) : null, 'jsonld' => property_jsonld($p, $photos)]);
    $cats = array_values(array_unique(array_filter(array_column($photos, 'category')))); ?>
  <section class="g-hero">
    <div class="g-hero-text">
      <?php $direct = direct_perks($p); ?>
      <span class="pill"><?= $direct && $direct[0] ? h($direct[0]) : $T('Book direct · best rate') ?></span>
      <h1><?= h($p['name']) ?></h1>
      <p class="lead"><?= h($tagline) ?></p>
      <?php if ($direct && $direct[1]): ?><ul class="direct-perks" aria-label="<?= $T('Why book direct') ?>"><?php foreach ($direct[1] as $perk): ?><li><?= icon('check') ?><?= h($perk) ?></li><?php endforeach; ?></ul><?php endif; ?>
    </div>
    <?php if ($photos): ?><div class="g-hero-img"><?= $img($photos[0], '(min-width: 900px) 55vw, 100vw', false, $p['name']) ?></div><?php endif; ?>
  </section>
  <section class="card search-card"><?php $searchForm($v, $serr); ?></section>

  <section class="public-facts">
    <div><b><?= $T('Check-in') ?></b><span><?= $T('from') ?> <?= h(substr($p['check_in_time'], 0, 5)) ?></span></div>
    <div><b><?= $T('Check-out') ?></b><span><?= $T('by') ?> <?= h(substr($p['check_out_time'], 0, 5)) ?></span></div>
    <div><b><?= $T('Location') ?></b><span><?= h(trim($p['city'] . ', ' . $p['country'], ', ')) ?></span></div>
  </section>

  <?php if (count($photos) > 1): ?>
  <section class="card" aria-labelledby="h-gal">
    <h2 id="h-gal"><?= $T('Gallery') ?></h2>
    <?php if (count($cats) > 1): ?><div class="gal-filter" role="group" aria-label="<?= $T('Filter photos') ?>"><button type="button" class="chip on" data-filter=""><?= $T('All') ?></button><?php foreach ($cats as $c): ?><button type="button" class="chip" data-filter="<?= h($c) ?>"><?= $T(PHOTO_CATEGORIES[$c] ?? $c) ?></button><?php endforeach; ?></div><?php endif; ?>
    <div class="gal-grid" data-gallery><?php foreach ($photos as $ph): ?><a href="<?= h(photo_url($pid, $ph['path'])) ?>" data-lightbox data-cat="<?= h((string)$ph['category']) ?>"><?= $img($ph, '(min-width: 900px) 25vw, 50vw', true, $p['name']) ?></a><?php endforeach; ?></div>
  </section>
  <?php endif; ?>

  <?php if ($pT['description']): ?><section class="card public-about"><h2><?= $T('About') ?></h2><p><?= nl2br(h($pT['description'])) ?></p></section><?php endif; ?>
  <?php if ($vid = video_embed_url($p['video_url'])): ?><section class="card"><div class="video"><iframe src="<?= h($vid) ?>" title="<?= h($p['name']) ?>" loading="lazy" allow="fullscreen; picture-in-picture" allowfullscreen></iframe></div></section><?php endif; ?>

  <?php if ($types): ?>
  <section aria-labelledby="h-rooms">
    <h2 id="h-rooms" class="sec-title"><?= $T('Rooms') ?></h2>
    <div class="room-tiles">
    <?php foreach ($types as $rt): $c = $cover[(int)$rt['id']] ?? null; ?>
      <a class="card room-tile" href="<?= h($url('/rooms/' . $rt['slug'])) ?>">
        <?php if ($c): ?><?= $img($c, '(min-width: 900px) 33vw, 100vw', true, $rt['name']) ?><?php else: ?><div class="rc-noimg"><?= icon('bed') ?></div><?php endif; ?>
        <span class="rt-body"><b><?= h($rt['name']) ?></b><small><?= $T('Up to {n} guests', ['n' => (int)$rt['max_occupancy']]) ?><?= $rt['bed_config'] ? ' · ' . h($rt['bed_config']) : '' ?></small>
          <span class="from"><?= $T('from') ?> <b><?= h(money($rt['base_rate'], $cur)) ?></b><?= approx_html($rt['base_rate'], $cur) ?> / <?= $T('night') ?></span></span>
      </a>
    <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($amenities): ?><section class="card"><h2><?= $T('Amenities') ?></h2><ul class="am-list"><?php foreach ($amenities as $a): ?><li><?= $T($a) ?></li><?php endforeach; ?></ul></section><?php endif; ?>

  <?php if ($p['latitude'] !== null && $p['longitude'] !== null): $la = (float)$p['latitude']; $lo = (float)$p['longitude']; ?>
  <section class="card"><h2><?= $T('Location') ?></h2>
    <p class="muted"><?= h(trim(implode(', ', array_filter([$p['address'], $p['city'], $p['district'], $p['country']])))) ?></p>
    <div class="map"><iframe title="<?= $T('Map') ?>" loading="lazy" src="https://www.openstreetmap.org/export/embed.html?bbox=<?= h(($lo - 0.02) . ',' . ($la - 0.012) . ',' . ($lo + 0.02) . ',' . ($la + 0.012)) ?>&amp;layer=mapnik&amp;marker=<?= h($la . ',' . $lo) ?>"></iframe></div>
    <p class="small"><a href="https://www.google.com/maps/search/?api=1&amp;query=<?= h($la . ',' . $lo) ?>" rel="noopener" target="_blank"><?= $T('Open in Google Maps') ?></a></p>
  </section>
  <?php endif; ?>

  <section class="card"><h2><?= $T('Policies') ?></h2>
    <dl class="facts">
      <div><dt><?= $T('Check-in') ?></dt><dd><?= $T('from') ?> <?= h(substr($p['check_in_time'], 0, 5)) ?></dd></div>
      <div><dt><?= $T('Check-out') ?></dt><dd><?= $T('by') ?> <?= h(substr($p['check_out_time'], 0, 5)) ?></dd></div>
      <div><dt><?= $T('Children') ?></dt><dd><?= $T('Children up to {n} stay free.', ['n' => (int)$p['infant_max_age']]) ?></dd></div>
    </dl>
    <?php if ($pT['cancellation_policy']): ?><details class="policy"><summary><?= $T('Cancellation policy') ?></summary><p><?= nl2br(h($pT['cancellation_policy'])) ?></p></details><?php endif; ?>
  </section>

  <section class="card reviews-ph"><h2><?= $T('Guest reviews') ?></h2><p class="muted"><?= $T('Reviews from our guests will appear here soon.') ?></p></section>
  <section class="card" id="enquiry"><h2><?= $T('Questions?') ?></h2><?php $contact(); ?><?php $enquiryForm(); ?></section>
<?php
    $foot();
    return;
}

// Search results (not indexed).
if ($results) analytics_event('view_item_list', ['items' => array_map(fn($r) => ['item_id' => (string)$r['room_type']['id'], 'item_name' => $r['room_type']['name']], $results)]);
$head(t('Choose your rooms'), ['noindex' => true]);
?>
  <section class="card search-card"><?php $searchForm($v, $serr, true); ?></section>
<?php if ($search): $steps(1); ?>
  <?php if ($needAges): ?>
    <form method="get" action="<?= h($url()) ?>" class="card form">
      <?php foreach (['check_in', 'check_out', 'adults', 'children'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h((string)$search['query'][$k]) ?>"><?php endforeach; ?>
      <h2><?= $T('How old are the children?') ?></h2>
      <p class="muted small"><?= $T('Ages on the day of check-in. Children up to {free} stay free; from {adult} they count as adults.', ['free' => (int)$p['infant_max_age'], 'adult' => (int)$p['child_max_age'] + 1]) ?></p>
      <div class="ages-row"><?php for ($i = 0; $i < (int)$search['query']['children']; $i++): ?>
        <label><?= $T('Child {n}', ['n' => $i + 1]) ?> <select name="ages[]" required><option value=""><?= $T('Age') ?></option><?php for ($a = 0; $a <= 17; $a++): ?><option value="<?= $a ?>"><?= $a ?></option><?php endfor; ?></select></label>
      <?php endfor; ?></div>
      <button class="btn accent" type="submit"><?= $T('Show rooms') ?></button>
    </form>
  <?php elseif (!$results): ?>
    <div class="card empty"><p><?= $T('No rooms are set up for online booking yet.') ?></p><?php $contact(); ?></div>
  <?php else: ?>
  <form method="get" action="<?= h($url('/extras')) ?>" class="results">
    <?php $hidden($sq($search)); ?>
    <?php foreach ($results as $r):
        $rt = tr_row($pid, 'room_type', $r['room_type']);
        $rid = (int)$rt['id'];
        $ph = rows('SELECT path, thumb_path, alt FROM room_type_photos WHERE property_id = ? AND room_type_id = ? ORDER BY sort_order, id LIMIT 5', [$pid, $rid]);
        $ams = rows('SELECT a.name FROM room_type_amenities r JOIN amenities a ON a.id = r.amenity_id WHERE r.property_id = ? AND r.room_type_id = ? AND a.is_active = 1 ORDER BY a.sort_order', [$pid, $rid]);
        $reason = ['sold_out' => t('Sold out for these dates'), 'min_stay' => t('Minimum stay {n} nights from this date', ['n' => $r['min_nights']]), 'too_many_guests' => t('Too many guests for the rooms left')][$r['reason']] ?? null; ?>
      <article class="card room-card<?= $r['available'] ? '' : ' off' ?>">
        <div class="rc-media" data-gallery>
          <?php if ($ph): ?><a href="<?= h(photo_url($pid, $ph[0]['path'])) ?>" data-lightbox><?= $img($ph[0], '(min-width: 900px) 30vw, 100vw', true, $rt['name']) ?></a>
            <?php if (count($ph) > 1): ?><div class="rc-thumbs"><?php foreach (array_slice($ph, 1) as $t2): ?><a href="<?= h(photo_url($pid, $t2['path'])) ?>" data-lightbox><img src="<?= h(photo_url($pid, $t2['thumb_path'] ?: $t2['path'])) ?>" alt="<?= h($t2['alt'] ?? '') ?>" loading="lazy" decoding="async"></a><?php endforeach; ?></div><?php endif; ?>
          <?php else: ?><div class="rc-noimg"><?= icon('bed') ?></div><?php endif; ?>
        </div>
        <div class="rc-body">
          <h2><a href="<?= h($url('/rooms/' . $rt['slug'])) ?>"><?= h($rt['name']) ?></a></h2>
          <p class="muted small"><?= $T('Up to {n} guests', ['n' => (int)$rt['max_occupancy']]) ?> (<?= h(tn((int)$rt['max_adults'], '{n} adult', '{n} adults') . ($rt['max_children'] ? ', ' . tn((int)$rt['max_children'], '{n} child', '{n} children') : '')) ?>)<?= $rt['bed_config'] ? ' · ' . h($rt['bed_config']) : '' ?><?= $rt['size_sqm'] ? ' · ' . (float)$rt['size_sqm'] . ' m²' : '' ?></p>
          <?php if ($rt['description']): ?><p class="rc-desc"><?= h(mb_strimwidth($rt['description'], 0, 220, '…')) ?></p><?php endif; ?>
          <?php if ($ams): ?><ul class="am-list"><?php foreach (array_slice($ams, 0, 8) as $a): ?><li><?= $T($a['name']) ?></li><?php endforeach; ?><?php if (count($ams) > 8): ?><li><?= $T('+{n} more', ['n' => count($ams) - 8]) ?></li><?php endif; ?></ul><?php endif; ?>
          <?php if ($rt['includes_all_rooms']): ?><p class="small"><b><?= $T('The whole property is yours.') ?></b></p><?php endif; ?>
          <?php if ($r['min_nights'] > 1 && $r['available']): ?><p class="small muted"><?= $T('Minimum stay {n} nights from this date.', ['n' => (int)$r['min_nights']]) ?></p><?php endif; ?>
        </div>
        <div class="rc-price">
          <?php if ($r['available']): ?>
            <?php if ($r['free'] <= 2): ?><span class="badge warn"><?= $T('{n} left', ['n' => (int)$r['free']]) ?></span><?php endif; ?>
            <p class="from"><?= $T('from') ?> <b><?= h(money($r['from'], $cur)) ?></b> / <?= $T('night') ?></p>
            <p class="total"><b><?= h(money($r['one_room']['line_total'], $cur)) ?></b><?= approx_html($r['one_room']['line_total'], $cur) ?><small><?= h(tn($search['nights'], '{n} night', '{n} nights')) ?>, <?= $T('1 room') ?><?= $r['fits_one'] ? '' : ' (' . h(tn($r['party_in_one'][0], '{n} adult', '{n} adults') . ($r['party_in_one'][1] ? ', ' . tn($r['party_in_one'][1], '{n} child', '{n} children') : '')) . ')' ?>, <?= $T('before tax') ?></small></p>
            <?php if (!$r['fits_one'] && $r['rooms_needed']): ?><p class="small muted"><?= $T('Your group needs {n} of these rooms.', ['n' => (int)$r['rooms_needed']]) ?></p><?php endif; ?>
            <label for="q<?= $rid ?>"><?= $T('Rooms') ?></label>
            <select id="q<?= $rid ?>" name="qty[<?= $rid ?>]"><?php for ($i = 0; $i <= min($r['free'], $rt['includes_all_rooms'] ? 1 : 10); $i++): ?><option value="<?= $i ?>"<?= $i === 0 ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select>
          <?php else: ?>
            <p class="unavail"><?= h($reason) ?></p>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
    <div class="results-bar"><span class="muted small"><?= $T('Prices are recalculated and checked again on the next step.') ?><?= $GLOBALS['__display_cur'] !== $cur ? ' ' . $T('Converted prices are approximate; you pay in {cur}.', ['cur' => $cur]) : '' ?></span><button class="btn accent lg" type="submit"><?= $T('Continue') ?></button></div>
  </form>
  <?php if (!array_filter(array_column($results, 'available'))): ?><div class="card"><p><?= $T('Nothing is free for these dates. Try other dates, or contact us.') ?></p><?php $contact(); ?></div><?php endif; ?>
  <?php endif; ?>
<?php endif;
$foot();
