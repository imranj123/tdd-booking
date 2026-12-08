<?php
declare(strict_types=1);

// Guest booking flow for one property. $params: property, base ('' on a custom domain, '/{slug}' on the platform), sub.
//   ''               search, then results when dates are given
//   'details'        GET: guest details form · POST: create the 15-minute hold
//   'review/{token}' review & pay (payment comes in Session 4)
$p = $params['property'];
$base = $params['base'];
$sub = $params['sub'];
$pid = (int)$p['id'];
$cur = $p['currency'];
$url = fn(string $path = '', array $q = []) => (($base . $path) ?: '/') . ($q ? '?' . http_build_query($q) : '');
$sq = fn(array $s) => ['check_in' => $s['check_in'], 'check_out' => $s['check_out'], 'adults' => $s['adults'], 'children' => $s['children']];
$wa = preg_replace('/\D/', '', (string)$p['whatsapp']);
$photos = rows('SELECT * FROM property_photos WHERE property_id = ? ORDER BY sort_order, id LIMIT 6', [$pid]);

$contact = function () use ($p, $wa): void { ?>
  <div class="public-actions">
    <?php if ($wa): ?><a class="btn accent" href="https://wa.me/<?= h($wa) ?>" rel="noopener">WhatsApp us</a><?php endif; ?>
    <?php if ($p['phone']): ?><a class="btn" href="tel:<?= h(preg_replace('/[^\d+]/', '', $p['phone'])) ?>">Call <?= h($p['phone']) ?></a><?php endif; ?>
    <?php if ($p['email']): ?><a class="btn ghost" href="mailto:<?= h($p['email']) ?>">Email us</a><?php endif; ?>
  </div>
<?php };

$searchForm = function (array $v, array $errors = [], bool $compact = false) use ($url, $p): void {
    $today = property_today($p); ?>
  <form method="get" action="<?= h($url()) ?>" class="search-bar<?= $compact ? ' compact' : '' ?>" role="search" aria-label="Check availability">
    <div class="sf<?= isset($errors['check_in']) ? ' has-error' : '' ?>"><label for="s_in">Check-in</label><input type="date" id="s_in" name="check_in" min="<?= h($today) ?>" value="<?= h($v['check_in'] ?? '') ?>" required></div>
    <div class="sf<?= isset($errors['check_out']) ? ' has-error' : '' ?>"><label for="s_out">Check-out</label><input type="date" id="s_out" name="check_out" min="<?= h($today) ?>" value="<?= h($v['check_out'] ?? '') ?>" required></div>
    <div class="sf sm"><label for="s_ad">Adults</label><select id="s_ad" name="adults"><?php for ($i = 1; $i <= 20; $i++): ?><option<?= (int)($v['adults'] ?? 2) === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select></div>
    <div class="sf sm"><label for="s_ch">Children</label><select id="s_ch" name="children"><?php for ($i = 0; $i <= 10; $i++): ?><option<?= (int)($v['children'] ?? 0) === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select></div>
    <button class="btn accent" type="submit">Check availability</button>
  </form>
  <?php if ($errors): ?><div class="flash err" role="alert"><?= h(implode(' ', $errors)) ?></div><?php endif;
};

$head = function (string $title, bool $hero = false) use ($p, $photos): void {
    layout_start($title, ['zone' => 'public', 'property' => $p]); ?>
  <header class="g-head">
    <a class="g-brand" href="<?= h($GLOBALS['__g_home']) ?>"><?php if ($logo = logo_url($p)): ?><img src="<?= h($logo) ?>" alt=""><?php endif; ?><span><?= h($p['name']) ?></span></a>
    <span class="muted small"><?= h(trim($p['city'] . ', ' . $p['country'], ', ')) ?></span>
  </header>
<?php };
$GLOBALS['__g_home'] = $url();
$foot = function () use ($p): void { ?>
  <footer class="public-foot">Secure booking with <?= h($p['name']) ?> · powered by <b>The Difference Digital</b></footer>
<?php layout_end(); };

/* ======================= Details: guest form and hold ======================= */
if ($sub === 'details') {
    [$search, $serr] = validate_search($p, $_GET);
    if ($serr) { flash(implode(' ', $serr), 'err'); redirect($url()); }
    [$sel, $rooms, $err] = check_selection($p, $search, $_GET['qty'] ?? []);
    if ($err) { flash($err, 'err'); redirect($url('', $sq($search))); }
    $price = price_booking($p, $search['check_in'], $search['check_out'], $rooms);
    $self = $url('/details', $sq($search) + ['qty' => $sel]);

    $v = ['dial' => '94', 'country' => 'Sri Lanka'];
    $errors = [];
    if (is_post()) {
        check_csrf();
        $v = array_map(fn($x) => is_string($x) ? trim($x) : '', array_intersect_key($_POST, array_flip(['name', 'email', 'dial', 'phone', 'country', 'special_requests', 'accept'])));
        if (mb_strlen($v['name'] ?? '') < 2 || mb_strlen($v['name']) > 150) $errors['name'] = 'Enter your full name.';
        if (!filter_var($v['email'] ?? '', FILTER_VALIDATE_EMAIL) || mb_strlen($v['email']) > 190) $errors['email'] = 'Enter a valid email address. Your confirmation goes here.';
        $dial = preg_replace('/\D/', '', $v['dial'] ?? '');
        $num = preg_replace('/\D/', '', $v['phone'] ?? '');
        if ($dial === '' || strlen($dial) > 4) $errors['phone'] = 'Choose your country code.';
        elseif (strlen($num) < 6 || strlen($dial . $num) > 15) $errors['phone'] = 'Enter a valid phone number.';
        if (!isset(COUNTRIES[$v['country'] ?? ''])) $errors['country'] = 'Choose your country.';
        if (mb_strlen($v['special_requests'] ?? '') > 2000) $errors['special_requests'] = 'Keep requests under 2000 characters.';
        if (($v['accept'] ?? '') !== '1') $errors['accept'] = 'Please accept the terms and cancellation policy.';
        if (!$errors) {
            try {
                $b = create_hold($p, $search, $sel, ['name' => $v['name'], 'email' => mb_strtolower($v['email']), 'phone' => '+' . $dial . ' ' . ltrim($num, '0'),
                    'country' => $v['country'], 'special_requests' => ($v['special_requests'] ?? '') ?: null]);
                redirect($url('/review/' . $b['manage_token']));
            } catch (HoldConflict $e) {
                flash($e->getMessage(), 'err');
                redirect($url('', $sq($search)));
            }
        }
    }

    $head('Your details');
    ?>
  <ol class="steps" aria-label="Booking steps"><li class="done">Dates</li><li class="done">Rooms</li><li class="on" aria-current="step">Your details</li><li>Review &amp; pay</li></ol>
  <div class="g-grid">
    <form method="post" action="<?= h($self) ?>" class="card form g-main" novalidate>
      <?= csrf_field() ?>
      <h1 class="g-title">Your details</h1>
      <?php if ($errors): ?><div class="flash err" role="alert">Please check the highlighted fields.</div><?php endif; ?>
      <?= field('name', ['label' => 'Full name', 'required' => true, 'maxlen' => 150, 'autocomplete' => 'name'], $v['name'] ?? '', $errors['name'] ?? null) ?>
      <?= field('email', ['label' => 'Email', 'type' => 'email', 'required' => true, 'maxlen' => 190], $v['email'] ?? '', $errors['email'] ?? null) ?>
      <div class="field<?= isset($errors['phone']) ? ' has-error' : '' ?>"><label for="f_phone">Phone (WhatsApp if you have it)</label>
        <div class="phone-row">
          <label class="sr-only" for="f_dial">Country code</label>
          <select id="f_dial" name="dial"><?php $seen = []; foreach (COUNTRIES as $c => $d): if ($d === '' || isset($seen[$d])) continue; $seen[$d] = 1; ?><option value="<?= h($d) ?>"<?= ($v['dial'] ?? '') === $d ? ' selected' : '' ?>>+<?= h($d) ?> <?= h($c) ?></option><?php endforeach; ?></select>
          <input type="tel" id="f_phone" name="phone" value="<?= h($v['phone'] ?? '') ?>" inputmode="tel" autocomplete="tel-national" placeholder="77 123 4567" required>
        </div><?php if (isset($errors['phone'])): ?><small class="error"><?= h($errors['phone']) ?></small><?php endif; ?></div>
      <?= field('country', ['label' => 'Country of residence', 'type' => 'select', 'required' => true, 'options' => array_combine(array_keys(COUNTRIES), array_keys(COUNTRIES))], $v['country'] ?? '', $errors['country'] ?? null) ?>
      <?= field('special_requests', ['label' => 'Special requests', 'type' => 'textarea', 'rows' => 3, 'maxlen' => 2000, 'placeholder' => 'Arrival time, dietary needs, celebrations…'], $v['special_requests'] ?? '', $errors['special_requests'] ?? null) ?>
      <?php if ($p['cancellation_policy'] || $p['terms']): ?>
        <details class="policy"><summary>Cancellation policy &amp; terms</summary>
          <?php if ($p['cancellation_policy']): ?><h3>Cancellation policy</h3><p><?= nl2br(h($p['cancellation_policy'])) ?></p><?php endif; ?>
          <?php if ($p['terms']): ?><h3>Terms</h3><p><?= nl2br(h($p['terms'])) ?></p><?php endif; ?>
        </details>
      <?php endif; ?>
      <div class="field check<?= isset($errors['accept']) ? ' has-error' : '' ?>"><label><input type="checkbox" name="accept" value="1"<?= ($v['accept'] ?? '') === '1' ? ' checked' : '' ?>> I accept the terms and the cancellation policy</label>
        <?php if (isset($errors['accept'])): ?><small class="error"><?= h($errors['accept']) ?></small><?php endif; ?></div>
      <div class="form-actions"><button class="btn accent lg" type="submit">Continue to review</button></div>
      <p class="muted small">We hold your rooms for <?= HOLD_MINUTES ?> minutes once you continue.</p>
    </form>
    <aside class="card g-side">
      <h2>Your stay</h2>
      <p class="stay-dates"><b><?= h(date('D j M Y', strtotime($search['check_in']))) ?></b> → <b><?= h(date('D j M Y', strtotime($search['check_out']))) ?></b><br><span class="muted"><?= $search['nights'] ?> night<?= $search['nights'] === 1 ? '' : 's' ?> · <?= $search['adults'] ?> adult<?= $search['adults'] === 1 ? '' : 's' ?><?= $search['children'] ? ' · ' . $search['children'] . ' child' . ($search['children'] === 1 ? '' : 'ren') : '' ?></span></p>
      <?= price_breakdown_html($price) ?>
      <p><a href="<?= h($url('', $sq($search))) ?>">Change rooms</a></p>
    </aside>
  </div>
<?php
    $foot();
    return;
}

/* ======================= Review & pay ======================= */
if (str_starts_with($sub, 'review/')) {
    $b = row('SELECT * FROM bookings WHERE property_id = ? AND manage_token = ?', [$pid, substr($sub, 7)]);
    if (!$b) abort(404);
    $pb = json_decode((string)$b['price_breakdown'], true) ?: null;
    $left = $b['hold_expires_at'] ? strtotime($b['hold_expires_at']) - time() : 0;
    $live = $b['status'] === 'pending' && $b['payment_status'] === 'unpaid' && $left > 0;
    $again = $url('', ['check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'adults' => $b['adults'], 'children' => $b['children']]);
    $gws = enabled_gateway_names(property_gateways($pid));

    $head('Review your booking');
    ?>
  <ol class="steps" aria-label="Booking steps"><li class="done">Dates</li><li class="done">Rooms</li><li class="done">Your details</li><li class="on" aria-current="step">Review &amp; pay</li></ol>
  <div class="g-grid">
    <section class="card g-main">
      <p class="eyebrow">Booking <?= h($b['reference']) ?></p>
      <?php if ($live): ?>
        <h1 class="g-title">Review &amp; pay</h1>
        <div class="hold-timer" data-countdown="<?= (int)$left ?>" role="timer" aria-live="polite">Your rooms are held for <b data-countdown-text><?= sprintf('%d:%02d', intdiv($left, 60), $left % 60) ?></b></div>
        <div class="hold-expired" hidden><b>Your hold has ended.</b> The rooms may still be free. <a href="<?= h($again) ?>">Search again</a></div>
      <?php elseif (in_array($b['status'], ['expired', 'pending'], true)): ?>
        <h1 class="g-title">This hold has ended</h1>
        <p>We held your rooms for <?= HOLD_MINUTES ?> minutes. They may still be free.</p>
        <p><a class="btn accent" href="<?= h($again) ?>">Search the same dates again</a></p>
      <?php else: ?>
        <h1 class="g-title">Booking <?= h(str_replace('_', ' ', $b['status'])) ?></h1>
      <?php endif; ?>
      <dl class="facts">
        <div><dt>Guest</dt><dd><?= h($b['guest_name']) ?><br><span class="muted small"><?= h($b['guest_email']) ?> · <?= h($b['guest_phone']) ?></span></dd></div>
        <div><dt>Check-in</dt><dd><?= h(date('D j M Y', strtotime($b['check_in']))) ?><br><span class="muted small">from <?= h(substr($p['check_in_time'], 0, 5)) ?></span></dd></div>
        <div><dt>Check-out</dt><dd><?= h(date('D j M Y', strtotime($b['check_out']))) ?><br><span class="muted small">by <?= h(substr($p['check_out_time'], 0, 5)) ?></span></dd></div>
        <div><dt>Guests</dt><dd><?= (int)$b['adults'] ?> adults<?= $b['children'] ? ', ' . (int)$b['children'] . ' children' : '' ?></dd></div>
      </dl>
      <?php if ($b['special_requests']): ?><p class="small"><b>Requests:</b> <?= nl2br(h($b['special_requests'])) ?></p><?php endif; ?>
      <?php if ($live): ?>
        <div class="pay-box">
          <h2>Payment</h2>
          <?php if ($gws): ?>
            <p class="muted">Pay <b><?= h(money($b['deposit_due'], $b['currency'])) ?></b> now with <?= h(implode(', ', $gws)) ?>.</p>
            <button class="btn accent lg" type="button" disabled>Online payment opens soon</button>
            <p class="muted small">Online payment is being connected. To confirm now, contact us with your reference <b><?= h($b['reference']) ?></b>.</p>
          <?php else: ?>
            <p>Online payment isn't available for this property yet. Contact us with your reference <b><?= h($b['reference']) ?></b> to confirm.</p>
          <?php endif; ?>
          <?php $contact(); ?>
        </div>
      <?php endif; ?>
    </section>
    <aside class="card g-side"><h2>Price</h2><?= $pb ? price_breakdown_html($pb) : '<p>' . h(money($b['total'], $b['currency'])) . '</p>' ?></aside>
  </div>
<?php
    $foot();
    return;
}

/* ======================= Search & results ======================= */
$hasSearch = isset($_GET['check_in']) || isset($_GET['check_out']);
[$search, $serr] = $hasSearch ? validate_search($p, $_GET) : [null, []];
$results = $search ? search_results($p, $search) : [];
$v = $search ?? ['check_in' => query('check_in'), 'check_out' => query('check_out'), 'adults' => query('adults', '2'), 'children' => query('children', '0')];

$head($search ? 'Choose your rooms' : $p['name']);
if (!$search): ?>
  <section class="g-hero">
    <div class="g-hero-text">
      <span class="pill">Book direct · best rate</span>
      <h1><?= h($p['name']) ?></h1>
      <p class="lead"><?= h(PROPERTY_TYPES[$p['type']] . (trim($p['city'] . ', ' . $p['district'], ', ') !== '' ? ' in ' . trim($p['city'] . ', ' . $p['district'], ', ') : '')) ?></p>
    </div>
    <?php if ($photos): ?><div class="g-gallery"><?php foreach ($photos as $i => $ph): ?><img src="<?= h(photo_url($pid, $i === 0 ? $ph['path'] : ($ph['thumb_path'] ?: $ph['path']))) ?>" alt="<?= h($ph['alt'] ?? '') ?>"<?= $i ? ' loading="lazy"' : '' ?>><?php endforeach; ?></div><?php endif; ?>
  </section>
<?php endif; ?>
  <section class="card search-card"><?php $searchForm($v, $serr, (bool)$search); ?></section>

<?php if (!$search): ?>
  <section class="public-facts">
    <div><b>Check-in</b><span>from <?= h(substr($p['check_in_time'], 0, 5)) ?></span></div>
    <div><b>Check-out</b><span>by <?= h(substr($p['check_out_time'], 0, 5)) ?></span></div>
    <div><b>Location</b><span><?= h(trim($p['city'] . ', ' . $p['country'], ', ')) ?></span></div>
  </section>
  <?php if ($p['description']): ?><section class="card public-about"><h2>About</h2><p><?= nl2br(h($p['description'])) ?></p></section><?php endif; ?>
<?php else: ?>
  <ol class="steps" aria-label="Booking steps"><li class="done">Dates</li><li class="on" aria-current="step">Rooms</li><li>Your details</li><li>Review &amp; pay</li></ol>
  <?php if (!$results): ?>
    <div class="card empty"><p>No rooms are set up for online booking yet.</p><?php $contact(); ?></div>
  <?php else: ?>
  <form method="get" action="<?= h($url('/details')) ?>" class="results">
    <?php foreach ($sq($search) as $k => $val): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$val) ?>"><?php endforeach; ?>
    <?php foreach ($results as $r):
        $rt = $r['room_type'];
        $rid = (int)$rt['id'];
        $ph = rows('SELECT path, thumb_path, alt FROM room_type_photos WHERE property_id = ? AND room_type_id = ? ORDER BY sort_order, id LIMIT 5', [$pid, $rid]);
        $ams = rows('SELECT a.name FROM room_type_amenities r JOIN amenities a ON a.id = r.amenity_id WHERE r.property_id = ? AND r.room_type_id = ? AND a.is_active = 1 ORDER BY a.sort_order', [$pid, $rid]);
        $reason = ['sold_out' => 'Sold out for these dates', 'min_stay' => 'Minimum stay ' . $r['min_nights'] . ' nights from this date', 'too_many_guests' => 'Too many guests for the rooms left'][$r['reason']] ?? null; ?>
      <article class="card room-card<?= $r['available'] ? '' : ' off' ?>">
        <div class="rc-media">
          <?php if ($ph): ?><img src="<?= h(photo_url($pid, $ph[0]['path'])) ?>" alt="<?= h($ph[0]['alt'] ?? $rt['name']) ?>" loading="lazy">
            <?php if (count($ph) > 1): ?><div class="rc-thumbs"><?php foreach (array_slice($ph, 1) as $t): ?><img src="<?= h(photo_url($pid, $t['thumb_path'] ?: $t['path'])) ?>" alt="<?= h($t['alt'] ?? '') ?>" loading="lazy"><?php endforeach; ?></div><?php endif; ?>
          <?php else: ?><div class="rc-noimg"><?= icon('bed') ?></div><?php endif; ?>
        </div>
        <div class="rc-body">
          <h2><?= h($rt['name']) ?></h2>
          <p class="muted small">Up to <?= (int)$rt['max_occupancy'] ?> guests (<?= (int)$rt['max_adults'] ?> adults<?= $rt['max_children'] ? ', ' . (int)$rt['max_children'] . ' children' : '' ?>)<?= $rt['bed_config'] ? ' · ' . h($rt['bed_config']) : '' ?><?= $rt['size_sqm'] ? ' · ' . (float)$rt['size_sqm'] . ' m²' : '' ?></p>
          <?php if ($rt['description']): ?><p class="rc-desc"><?= h(mb_strimwidth($rt['description'], 0, 220, '…')) ?></p><?php endif; ?>
          <?php if ($ams): ?><ul class="am-list"><?php foreach (array_slice($ams, 0, 8) as $a): ?><li><?= h($a['name']) ?></li><?php endforeach; ?><?php if (count($ams) > 8): ?><li>+<?= count($ams) - 8 ?> more</li><?php endif; ?></ul><?php endif; ?>
          <?php if ($rt['includes_all_rooms']): ?><p class="small"><b>The whole property is yours.</b></p><?php endif; ?>
          <?php if ($r['min_nights'] > 1 && $r['available']): ?><p class="small muted">Minimum stay <?= (int)$r['min_nights'] ?> nights from this date.</p><?php endif; ?>
        </div>
        <div class="rc-price">
          <?php if ($r['available']): ?>
            <?php if ($r['free'] <= 2): ?><span class="badge warn"><?= (int)$r['free'] ?> left</span><?php endif; ?>
            <p class="from">from <b><?= h(money($r['from'], $cur)) ?></b> / night</p>
            <p class="total"><b><?= h(money($r['one_room']['line_total'], $cur)) ?></b><small><?= $search['nights'] ?> night<?= $search['nights'] === 1 ? '' : 's' ?>, 1 room<?= $r['fits_one'] ? '' : ' (' . $r['party_in_one'][0] . ' adults' . ($r['party_in_one'][1] ? ', ' . $r['party_in_one'][1] . ' children' : '') . ')' ?>, before tax</small></p>
            <?php if (!$r['fits_one'] && $r['rooms_needed']): ?><p class="small muted">Your group needs <?= (int)$r['rooms_needed'] ?> of these rooms.</p><?php endif; ?>
            <label for="q<?= $rid ?>">Rooms</label>
            <select id="q<?= $rid ?>" name="qty[<?= $rid ?>]"><?php for ($i = 0; $i <= min($r['free'], $rt['includes_all_rooms'] ? 1 : 10); $i++): ?><option value="<?= $i ?>"<?= $i === 0 ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select>
          <?php else: ?>
            <p class="unavail"><?= h($reason) ?></p>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
    <div class="results-bar"><span class="muted small">Prices are recalculated and checked again on the next step.</span><button class="btn accent lg" type="submit">Continue</button></div>
  </form>
  <?php if (!array_filter(array_column($results, 'available'))): ?><div class="card"><p>Nothing is free for these dates. Try other dates, or contact us.</p><?php $contact(); ?></div><?php endif; ?>
  <?php endif; ?>
<?php endif;
$foot();
