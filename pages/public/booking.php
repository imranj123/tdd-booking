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
$url = fn(string $path = '', array $q = []) => (($base . $path) ?: '/') . ($q ? '?' . http_build_query($q) : '');
$sq = fn(array $s) => $s['query'] ?? ['check_in' => $s['check_in'], 'check_out' => $s['check_out'], 'adults' => $s['adults'], 'children' => $s['children']];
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

// Closed for new online bookings (TDD statement overdue > 30 days and the platform setting is on). Existing guest links keep working.
if (($sub === '' || $sub === 'details') && booking_page_suspended($p)) {
    $head($p['name']); ?>
  <section class="card"><h1 class="g-title"><?= h($p['name']) ?></h1><p>Online booking is not available right now. Please contact us directly to book.</p><?php $contact(); ?></section>
<?php
    $foot();
    return;
}

/* ======================= Enhance your stay: add-ons and extra beds ======================= */
$typesById = function () use ($pid): array { $t = []; foreach (rows('SELECT * FROM room_types WHERE property_id = ? AND is_active = 1', [$pid]) as $r) $t[(int)$r['id']] = $r; return $t; };
$extrasIn = fn(array $in) => ['addons' => addon_selection_from($in), 'beds' => array_filter(array_map('intval', is_array($in['beds'] ?? null) ? $in['beds'] : []), fn($n) => $n > 0)];
$extrasQuery = fn(array $x) => array_filter(['addons' => $x['addons'] ?: null, 'beds' => $x['beds'] ?: null]);
if ($sub === 'extras') {
    [$search, $serr] = validate_search($p, $_GET);
    if ($serr) { flash(implode(' ', $serr), 'err'); redirect($url()); }
    [$sel, $rooms, $err] = check_selection($p, $search, $_GET['qty'] ?? []);
    if ($err) { flash($err, 'err'); redirect($url('', $sq($search))); }
    $types = $typesById();
    $x = $extrasIn($_GET);
    $offer = [];
    foreach (active_addons($pid) as $a) if (!addon_offerable($p, $a, $search['check_in'], array_keys($sel))) $offer[] = $a;
    $bedTypes = array_filter(array_keys($sel), fn($id) => (int)$types[$id]['extra_bed_max'] > 0 && $types[$id]['extra_bed_rate'] !== null);
    $next = $url('/details', $sq($search) + ['qty' => $sel]);
    if (!$offer && !$bedTypes) redirect($next);
    $guests = $search['adults'] + $search['children'] - (int)($search['infants_in_children'] ?? 0);
    $head('Enhance your stay'); ?>
  <ol class="steps" aria-label="Booking steps"><li class="done">Dates</li><li class="done">Rooms</li><li class="on" aria-current="step">Extras</li><li>Your details</li><li>Review &amp; pay</li></ol>
  <form method="get" action="<?= h($url('/details')) ?>" class="card form g-main">
    <?php foreach ($sq($search) as $k => $val): if (is_array($val)) { foreach ($val as $i => $vv): ?><input type="hidden" name="<?= h($k) ?>[<?= (int)$i ?>]" value="<?= h((string)$vv) ?>"><?php endforeach; continue; } ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$val) ?>"><?php endforeach; ?>
    <?php foreach ($sel as $rid => $q): ?><input type="hidden" name="qty[<?= (int)$rid ?>]" value="<?= (int)$q ?>"><?php endforeach; ?>
    <h1 class="g-title">Enhance your stay</h1>
    <p class="muted">All optional. You can also ask us for these later.</p>
    <?php foreach ($bedTypes as $rid): $max = (int)$types[$rid]['extra_bed_max'] * $sel[$rid]; ?>
      <div class="addon-card"><div><b>Extra bed · <?= h($types[$rid]['name']) ?></b><small><?= h(money($types[$rid]['extra_bed_rate'], $cur)) ?> / night</small></div>
        <label class="sr-only" for="bed<?= (int)$rid ?>">Extra beds</label><select id="bed<?= (int)$rid ?>" name="beds[<?= (int)$rid ?>]"><?php for ($i = 0; $i <= $max; $i++): ?><option<?= (int)($x['beds'][$rid] ?? 0) === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select></div>
    <?php endforeach; ?>
    <?php foreach ($offer as $a): $aid = (int)$a['id']; $cur_qty = (int)($x['addons'][$aid]['qty'] ?? 0); ?>
      <div class="addon-card">
        <?php if ($a['photo_path']): ?><img src="<?= h(photo_url($pid, $a['photo_path'])) ?>" alt="" loading="lazy"><?php endif; ?>
        <div><b><?= h($a['name']) ?></b><small><?= h(money($a['price'], $cur) . ADDON_PRICE_SUFFIX[$a['pricing_type']]) ?><?= in_array($a['pricing_type'], ['per_guest', 'per_guest_night'], true) ? ' · ' . $guests . ' guests' : '' ?></small>
          <?php if ($a['description']): ?><p class="small muted"><?= h($a['description']) ?></p><?php endif; ?>
          <?php foreach (addon_info_fields($a) as $label): ?><label class="small"><?= h($label) ?> <input type="text" name="addons[<?= $aid ?>][info][<?= h($label) ?>]" value="<?= h($x['addons'][$aid]['info'][$label] ?? '') ?>" maxlength="200"></label><?php endforeach; ?>
        </div>
        <?php if ($a['pricing_type'] === 'per_item'): ?>
          <label class="sr-only" for="ad<?= $aid ?>">Quantity</label><select id="ad<?= $aid ?>" name="addons[<?= $aid ?>][qty]"><?php for ($i = 0; $i <= (int)$a['max_quantity']; $i++): ?><option<?= $cur_qty === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select>
        <?php else: ?>
          <label class="addon-check"><input type="checkbox" name="addons[<?= $aid ?>][qty]" value="1"<?= $cur_qty ? ' checked' : '' ?>> Add</label>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <div class="form-actions"><button class="btn accent lg" type="submit">Continue</button> <a class="btn ghost" href="<?= h($next) ?>">Skip</a></div>
  </form>
<?php
    $foot();
    return;
}

/* ======================= Details: guest form and hold ======================= */
if ($sub === 'details') {
    [$search, $serr] = validate_search($p, $_GET);
    if ($serr) { flash(implode(' ', $serr), 'err'); redirect($url()); }
    [$sel, $rooms, $err] = check_selection($p, $search, $_GET['qty'] ?? []);
    if ($err) { flash($err, 'err'); redirect($url('', $sq($search))); }
    $x = $extrasIn($_GET);
    $back = $url('/extras', $sq($search) + ['qty' => $sel] + $extrasQuery($x));
    try { $rooms = room_extras($rooms, $search, $sel, $typesById(), $x['beds']); } catch (HoldConflict $e) { flash($e->getMessage(), 'err'); redirect($back); }
    $price = price_booking($p, $search['check_in'], $search['check_out'], $rooms, ['addons' => $x['addons'],
        'guests' => array_sum(array_map(fn($r) => $r['adults'] + $r['children'], $rooms))]);
    if ($price['addon_errors']) { flash(implode(' ', $price['addon_errors']), 'err'); redirect($back); }
    $self = $url('/details', $sq($search) + ['qty' => $sel] + $extrasQuery($x));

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
                    'country' => $v['country'], 'special_requests' => ($v['special_requests'] ?? '') ?: null], 'website', ['addons' => $x['addons'], 'beds' => $x['beds']]);
                redirect($url('/review/' . $b['manage_token']));
            } catch (HoldConflict $e) {
                flash($e->getMessage(), 'err');
                redirect($url('', $sq($search)));
            }
        }
    }

    $head('Your details');
    ?>
  <ol class="steps" aria-label="Booking steps"><li class="done">Dates</li><li class="done">Rooms</li><li class="done">Extras</li><li class="on" aria-current="step">Your details</li><li>Review &amp; pay</li></ol>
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
      <p><a href="<?= h($url('', $sq($search))) ?>">Change rooms</a> · <a href="<?= h($back) ?>">Change extras</a></p>
    </aside>
  </div>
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
    $final = in_array($b['status'], ['confirmed', 'checked_in', 'checked_out', 'cancelled', 'expired', 'no_show', 'payment_conflict'], true) || $b['awaiting_approval'];

    // Status JSON for the return page (never changes anything).
    if ($step === 'status') {
        set_header('Content-Type', 'application/json');
        set_header('Cache-Control', 'no-store');
        echo e_json(['status' => $b['status'], 'label' => booking_status_label($b), 'final' => (bool)$final]);
        return;
    }
    if ($step === 'manage' && isset($mm[3])) {
        if (!in_array($b['status'], ['confirmed', 'checked_in', 'checked_out'], true)) abort(404);
        set_header('Content-Type', 'application/pdf');
        set_header('Content-Disposition', 'inline; filename="voucher-' . $b['reference'] . '.pdf"');
        echo booking_voucher_pdf($b, $p);
        return;
    }
    // PayHere cancel_url: the guest gave up, so the hold is released now.
    if ($step === 'cancel') {
        if ($b['status'] === 'pending' && $b['payment_status'] === 'unpaid' && !$b['awaiting_approval']) {
            $b = release_booking($b, 'expired');
            log_activity('payment.cancelled_by_guest', ['property_id' => $pid, 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference']]]);
        }
        flash('Payment cancelled. Your rooms were released.', 'err');
        redirect($again);
    }
    if ($step === 'review' && is_post() && isset($_POST['promo_code'])) {
        if (!$live) { flash('This hold has ended. Please search again.', 'err'); redirect($tok('review')); }
        [$b, $perr, $note] = apply_promo_code($b, isset($_POST['remove']) ? '' : mb_substr((string)$_POST['promo_code'], 0, 40));
        if ($perr) flash($perr, 'err');
        elseif ($note) flash($note);
        elseif (!isset($_POST['remove'])) flash('Code applied.');
        redirect($tok('review'));
    }
    if ($step === 'review' && is_post()) {
        $provider = (string)($_POST['gateway'] ?? '');
        if (!$live) { flash('This hold has ended. Please search again.', 'err'); redirect($tok('review')); }
        if (!isset($gws[$provider])) { flash('Choose how you would like to pay.', 'err'); redirect($tok('review')); }
        if ($provider === 'payhere') {
            $g = gateway_for($p, 'payhere', ['return' => guest_url($p, '/payment/' . $token), 'cancel' => guest_url($p, '/cancel/' . $token), 'notify' => app_url('/payments/payhere/notify')]);
            $co = $g->createCheckout($b, $b['deposit_due']);
            update_where('bookings', ['payment_method' => 'payhere', 'updated_at' => now()], 'id = ? AND property_id = ?', [$b['id'], $pid]);
            log_activity('payment.checkout_started', ['property_id' => $pid, 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'provider' => 'payhere', 'amount' => $b['deposit_due']]]);
            $head('Redirecting to payment'); ?>
  <section class="card g-main narrow">
    <h1 class="g-title">Taking you to PayHere…</h1>
    <p>You will pay <b><?= h(money($b['deposit_due'], $b['currency'])) ?></b> on PayHere's secure page.</p>
    <form method="post" action="<?= h($co['url']) ?>" data-autosubmit>
      <?php foreach ($co['fields'] as $k => $val): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$val) ?>"><?php endforeach; ?>
      <button class="btn accent lg" type="submit">Continue to PayHere</button>
    </form>
  </section>
<?php       $foot();
            return;
        }
        if (!choose_manual_payment($b, $provider)) { flash('Sorry, these rooms are no longer free. Please search again.', 'err'); redirect($again); }
        redirect($tok('manage'));
    }
    if ($step === 'manage' && is_post()) {
        if (($_POST['action'] ?? '') === 'cancel' && guest_can_cancel($b, $p)) {
            cancel_booking($b, 'guest', trim((string)($_POST['reason'] ?? '')) ?: null);
            flash('Your booking was cancelled. Any refund is arranged by the property.');
        }
        redirect($tok('manage'));
    }

    $facts = function () use ($b, $p): void { ?>
      <dl class="facts">
        <div><dt>Guest</dt><dd><?= h($b['guest_name']) ?><br><span class="muted small"><?= h($b['guest_email']) ?> · <?= h($b['guest_phone']) ?></span></dd></div>
        <div><dt>Check-in</dt><dd><?= h(date('D j M Y', strtotime($b['check_in']))) ?><br><span class="muted small">from <?= h(substr($p['check_in_time'], 0, 5)) ?></span></dd></div>
        <div><dt>Check-out</dt><dd><?= h(date('D j M Y', strtotime($b['check_out']))) ?><br><span class="muted small">by <?= h(substr($p['check_out_time'], 0, 5)) ?></span></dd></div>
        <div><dt>Guests</dt><dd><?= (int)$b['adults'] ?> adults<?= $b['children'] ? ', ' . (int)$b['children'] . ' children' : '' ?></dd></div>
        <div><dt>Paid</dt><dd><?= h(money($b['amount_paid'], $b['currency'])) ?> of <?= h(money($b['total'], $b['currency'])) ?></dd></div>
      </dl>
      <?php if ($b['special_requests']): ?><p class="small"><b>Requests:</b> <?= nl2br(h($b['special_requests'])) ?></p><?php endif;
    };
    $side = '<aside class="card g-side"><h2>Price</h2>' . ($pb ? price_breakdown_html($pb) : '<p>' . h(money($b['total'], $b['currency'])) . '</p>') . '</aside>';

    if ($step === 'payment') {
        $head('Payment'); ?>
  <div class="g-grid">
    <section class="card g-main" data-poll="<?= h($tok('status')) ?>" data-poll-done="<?= h($tok('manage')) ?>">
      <p class="eyebrow">Booking <?= h($b['reference']) ?></p>
      <?php if ($final): ?>
        <h1 class="g-title"><?= h(booking_status_label($b)) ?></h1>
        <p><a class="btn accent" href="<?= h($tok('manage')) ?>">View your booking</a></p>
      <?php else: ?>
        <h1 class="g-title">Checking your payment…</h1>
        <p data-poll-text>We are waiting for PayHere to confirm your payment. This page updates by itself.</p>
        <p class="muted small">If nothing changes in a few minutes, you will get an email, or contact us with your reference.</p>
      <?php endif; ?>
      <?php $contact(); ?>
    </section>
    <?= $side ?>
  </div>
<?php   $foot();
        return;
    }

    if ($step === 'manage') {
        $head('Your booking'); ?>
  <div class="g-grid">
    <section class="card g-main">
      <p class="eyebrow">Booking <?= h($b['reference']) ?></p>
      <h1 class="g-title"><?= h(booking_status_label($b)) ?></h1>
      <?php if ($b['awaiting_approval']): ?><p>Your dates are reserved. <?= h($p['name']) ?> will confirm your booking shortly.</p><?php endif; ?>
      <?php if ($b['status'] === 'payment_conflict'): ?><p>We received your payment but need to confirm your rooms by hand. We will contact you shortly.</p><?php endif; ?>
      <?php $facts(); ?>
      <div class="public-actions">
        <?php if (in_array($b['status'], ['confirmed', 'checked_in', 'checked_out'], true)): ?><a class="btn accent" href="<?= h($tok('manage') . '/voucher') ?>">Download voucher (PDF)</a><?php endif; ?>
      </div>
      <?php if (guest_can_cancel($b, $p)): ?>
        <details class="policy"><summary>Cancel this booking</summary>
          <?php if ($p['cancellation_policy']): ?><p class="small"><?= nl2br(h($p['cancellation_policy'])) ?></p><?php endif; ?>
          <p class="small">Refunds are arranged by the property directly.</p>
          <form method="post" action="<?= h($tok('manage')) ?>" class="form" data-confirm="Cancel this booking? This cannot be undone.">
            <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
            <?= field('reason', ['label' => 'Reason (optional)', 'maxlen' => 255], '') ?>
            <button class="btn danger" type="submit">Cancel booking</button>
          </form>
        </details>
      <?php elseif (in_array($b['status'], ['pending', 'confirmed'], true)): ?>
        <p class="small muted">To change or cancel, please contact us.</p>
      <?php endif; ?>
      <?php $contact(); ?>
    </section>
    <?= $side ?>
  </div>
<?php   $foot();
        return;
    }

    // Review & pay
    $head('Review your booking');
    ?>
  <ol class="steps" aria-label="Booking steps"><li class="done">Dates</li><li class="done">Rooms</li><li class="done">Extras</li><li class="done">Your details</li><li class="on" aria-current="step">Review &amp; pay</li></ol>
  <div class="g-grid">
    <section class="card g-main">
      <p class="eyebrow">Booking <?= h($b['reference']) ?></p>
      <?php if ($live): ?>
        <h1 class="g-title">Review &amp; pay</h1>
        <div class="hold-timer" data-countdown="<?= (int)$left ?>" role="timer" aria-live="polite">Your rooms are held for <b data-countdown-text><?= sprintf('%d:%02d', intdiv($left, 60), $left % 60) ?></b></div>
        <div class="hold-expired" hidden><b>Your hold has ended.</b> The rooms may still be free. <a href="<?= h($again) ?>">Search again</a></div>
      <?php elseif ($final): ?>
        <h1 class="g-title"><?= h(booking_status_label($b)) ?></h1>
        <p><a class="btn" href="<?= h($tok('manage')) ?>">View your booking</a></p>
      <?php else: ?>
        <h1 class="g-title">This hold has ended</h1>
        <p>We held your rooms for <?= HOLD_MINUTES ?> minutes. They may still be free.</p>
        <p><a class="btn accent" href="<?= h($again) ?>">Search the same dates again</a></p>
      <?php endif; ?>
      <?php $facts(); ?>
      <?php if ($live): ?>
        <form method="post" action="<?= h($tok('review')) ?>" class="promo-form">
          <?= csrf_field() ?>
          <label for="promo">Promo code</label>
          <div class="inline-form"><input id="promo" name="promo_code" value="<?= h($b['promo_code'] ?? '') ?>" maxlength="40" autocomplete="off" autocapitalize="characters">
            <button class="btn" type="submit">Apply</button><?php if ($b['promo_code']): ?><button class="btn ghost" type="submit" name="remove" value="1">Remove</button><?php endif; ?></div>
        </form>
        <div class="pay-box">
          <h2>Payment</h2>
          <?php if ($gws): ?>
            <form method="post" action="<?= h($tok('review')) ?>" class="form">
              <?= csrf_field() ?>
              <fieldset class="gw-list"><legend class="sr-only">How would you like to pay?</legend>
              <?php $first = true; foreach ($gws as $prov => $name):
                  $def = PAYMENT_GATEWAYS[$prov];
                  $note = $prov === 'payhere' ? 'Pay ' . money($b['deposit_due'], $b['currency']) . ' now by card' . (to_cents($b['balance_due']) > 0 ? ', ' . money($b['balance_due'], $b['currency']) . ' at the property' : '')
                      : ((gateway_config(property_gateways($pid)[$prov])['instructions'] ?? '') ?: ($prov === 'pay_at_property' ? 'Pay the full amount when you arrive.' : 'Pay by bank transfer; the property sends the details.')); ?>
                <label class="gw-opt"><input type="radio" name="gateway" value="<?= h($prov) ?>"<?= $first ? ' checked' : '' ?>> <span><b><?= h($name) ?></b><small><?= h($note) ?></small></span></label>
              <?php $first = false; endforeach; ?>
              </fieldset>
              <button class="btn accent lg" type="submit">Confirm and pay</button>
            </form>
          <?php else: ?>
            <p>Online booking isn't available for this property yet. Contact us with your reference <b><?= h($b['reference']) ?></b> to confirm.</p>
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

/* ======================= Search & results ======================= */
$hasSearch = isset($_GET['check_in']) || isset($_GET['check_out']);
[$search, $serr] = $hasSearch ? validate_search($p, $_GET) : [null, []];
$needAges = $search && $search['query']['children'] > 0 && $search['ages'] === null;
$results = $search && !$needAges ? search_results($p, $search) : [];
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
  <ol class="steps" aria-label="Booking steps"><li class="done">Dates</li><li class="on" aria-current="step">Rooms</li><li>Extras</li><li>Your details</li><li>Review &amp; pay</li></ol>
  <?php if ($needAges): ?>
    <form method="get" action="<?= h($url()) ?>" class="card form">
      <?php foreach (['check_in', 'check_out', 'adults', 'children'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h((string)$search['query'][$k]) ?>"><?php endforeach; ?>
      <h2>How old are the children?</h2>
      <p class="muted small">Ages on the day of check-in. Children up to <?= (int)$p['infant_max_age'] ?> stay free; from <?= (int)$p['child_max_age'] + 1 ?> they count as adults.</p>
      <div class="ages-row"><?php for ($i = 0; $i < (int)$search['query']['children']; $i++): ?>
        <label>Child <?= $i + 1 ?> <select name="ages[]" required><option value="">Age</option><?php for ($a = 0; $a <= 17; $a++): ?><option value="<?= $a ?>"><?= $a ?></option><?php endfor; ?></select></label>
      <?php endfor; ?></div>
      <button class="btn accent" type="submit">Show rooms</button>
    </form>
  <?php elseif (!$results): ?>
    <div class="card empty"><p>No rooms are set up for online booking yet.</p><?php $contact(); ?></div>
  <?php else: ?>
  <form method="get" action="<?= h($url('/extras')) ?>" class="results">
    <?php foreach ($sq($search) as $k => $val): if (is_array($val)) { foreach ($val as $i => $vv): ?><input type="hidden" name="<?= h($k) ?>[<?= (int)$i ?>]" value="<?= h((string)$vv) ?>"><?php endforeach; continue; } ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$val) ?>"><?php endforeach; ?>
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
