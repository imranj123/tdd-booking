<?php
declare(strict_types=1);

// Manual booking (walk-in, phone, WhatsApp). Same availability and pricing engines as the website.
// A price override needs bookings.override and a reason; it is logged with the engine price.
$pid = tenant_id();
$p = current_property();
$types = scoped_rows('room_types', 'is_active = 1', [], 'sort_order, id');
$canOverride = can('bookings.override');
$v = ['check_in' => query('check_in', property_today($p)), 'check_out' => query('check_out'), 'adults' => '2', 'children' => '0', 'country' => 'Sri Lanka', 'qty' => []];
$errors = [];
$price = null;
$fail = null;

if (is_post()) {
    $v = array_map(fn($x) => is_string($x) ? trim($x) : $x, array_intersect_key($_POST, array_flip(['check_in', 'check_out', 'adults', 'children', 'name', 'email', 'phone', 'country', 'special_requests', 'override_total', 'override_reason', 'qty', 'go', 'promo_code'])));
    [$search, $serr] = validate_search($p, $v);
    $errors += $serr;
    if (!$serr) {
        [$sel, $rooms, $err] = check_selection($p, $search, $v['qty'] ?? []);
        if ($err) $fail = $err;
        else $price = price_booking($p, $search['check_in'], $search['check_out'], $rooms);
    }
    if (mb_strlen($v['name'] ?? '') < 2 || mb_strlen($v['name']) > 150) $errors['name'] = 'Enter the guest name.';
    if (($v['email'] ?? '') !== '' && (!filter_var($v['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($v['email']) > 190)) $errors['email'] = 'Enter a valid email or leave it empty.';
    if (strlen(preg_replace('/\D/', '', $v['phone'] ?? '')) < 6 || mb_strlen($v['phone']) > 30) $errors['phone'] = 'Enter a phone number.';
    if (mb_strlen($v['special_requests'] ?? '') > 2000) $errors['special_requests'] = 'Keep it under 2000 characters.';
    $override = null;
    if ($canOverride && ($v['override_total'] ?? '') !== '') {
        if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $v['override_total'])) $errors['override_total'] = 'Enter an amount like 25000.00.';
        if (mb_strlen($v['override_reason'] ?? '') < 3) $errors['override_reason'] = 'Say why the price is different.';
        $override = ['total' => from_cents(to_cents($v['override_total'] ?? '0')), 'reason' => mb_substr($v['override_reason'] ?? '', 0, 255)];
    }
    if (($v['go'] ?? '') === 'save' && !$errors && !$fail && $price) {
        try {
            $b = create_manual_booking($p, $search, $sel, ['name' => $v['name'], 'email' => mb_strtolower($v['email'] ?? ''), 'phone' => $v['phone'],
                'country' => isset(COUNTRIES[$v['country'] ?? '']) ? $v['country'] : null, 'special_requests' => ($v['special_requests'] ?? '') ?: null], $override, ($v['promo_code'] ?? '') !== '' ? ['promo_code' => $v['promo_code']] : []);
            flash('Booking ' . $b['reference'] . ' created and confirmed.');
            redirect('/dashboard/bookings/' . (int)$b['id']);
        } catch (HoldConflict $e) {
            $fail = $e->getMessage();
        }
    }
}

layout_start('New booking', ['zone' => 'dashboard']);
page_head('New booking', 'For walk-ins, phone and WhatsApp bookings. Rooms are checked and priced like a website booking.', '<a class="btn ghost" href="/dashboard/bookings">Back to bookings</a>');
?>
<form method="post" action="/dashboard/bookings/new" class="card form" novalidate>
  <?= csrf_field() ?>
  <?php if ($fail): ?><div class="flash err" role="alert"><?= h($fail) ?></div><?php endif; ?>
  <h2>Stay</h2>
  <div class="grid-2">
    <?= field('check_in', ['label' => 'Check-in', 'type' => 'date', 'required' => true], $v['check_in'] ?? '', $errors['check_in'] ?? null) ?>
    <?= field('check_out', ['label' => 'Check-out', 'type' => 'date', 'required' => true], $v['check_out'] ?? '', $errors['check_out'] ?? null) ?>
    <?= field('adults', ['label' => 'Adults', 'type' => 'int', 'required' => true], (string)($v['adults'] ?? '2'), $errors['adults'] ?? null) ?>
    <?= field('children', ['label' => 'Children', 'type' => 'int'], (string)($v['children'] ?? '0'), $errors['children'] ?? null) ?>
  </div>
  <h2>Rooms</h2>
  <?php if (!$types): ?><p class="muted">Add a room type first.</p><?php endif; ?>
  <div class="grid-2">
  <?php foreach ($types as $t): $q = (int)($v['qty'][$t['id']] ?? 0); ?>
    <div class="field"><label for="q<?= (int)$t['id'] ?>"><?= h($t['name']) ?></label>
      <select id="q<?= (int)$t['id'] ?>" name="qty[<?= (int)$t['id'] ?>]"><?php for ($i = 0; $i <= 10; $i++): ?><option<?= $q === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select></div>
  <?php endforeach; ?>
  </div>
  <h2>Guest</h2>
  <div class="grid-2">
    <?= field('name', ['label' => 'Full name', 'required' => true, 'maxlen' => 150], $v['name'] ?? '', $errors['name'] ?? null) ?>
    <?= field('phone', ['label' => 'Phone', 'type' => 'tel', 'required' => true, 'maxlen' => 30], $v['phone'] ?? '', $errors['phone'] ?? null) ?>
    <?= field('email', ['label' => 'Email (for the confirmation)', 'type' => 'email', 'maxlen' => 190], $v['email'] ?? '', $errors['email'] ?? null) ?>
    <?= field('country', ['label' => 'Country', 'type' => 'select', 'options' => array_combine(array_keys(COUNTRIES), array_keys(COUNTRIES))], $v['country'] ?? '', null) ?>
  </div>
  <?= field('promo_code', ['label' => 'Promo code (optional)', 'maxlen' => 40, 'help' => 'Add-ons can be added on the booking once it is created.'], $v['promo_code'] ?? '', $errors['promo_code'] ?? null) ?>
  <?= field('special_requests', ['label' => 'Requests', 'type' => 'textarea', 'rows' => 2, 'maxlen' => 2000], $v['special_requests'] ?? '', $errors['special_requests'] ?? null) ?>
  <?php if ($price): ?><h2>Price</h2><?= price_breakdown_html($price) ?><?php endif; ?>
  <?php if ($canOverride): ?>
    <details class="policy"<?= ($v['override_total'] ?? '') !== '' ? ' open' : '' ?>><summary>Override the total price</summary>
      <div class="grid-2">
        <?= field('override_total', ['label' => 'New total (' . $p['currency'] . ')'], $v['override_total'] ?? '', $errors['override_total'] ?? null) ?>
        <?= field('override_reason', ['label' => 'Reason (saved in the log)', 'maxlen' => 255], $v['override_reason'] ?? '', $errors['override_reason'] ?? null) ?>
      </div>
    </details>
  <?php endif; ?>
  <div class="form-actions">
    <button class="btn" type="submit" name="go" value="check">Check rooms &amp; price</button>
    <button class="btn pri" type="submit" name="go" value="save">Create confirmed booking</button>
  </div>
</form>
<?php
layout_end();
