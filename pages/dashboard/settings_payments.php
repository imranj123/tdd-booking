<?php
declare(strict_types=1);

// PayHere merchant settings. Guest money goes straight to the property's own PayHere account.
// The merchant secret is encrypted before it touches the database and is never shown again.
$pid = tenant_id();
$s = scoped_rows('property_payment_settings')[0] ?? null;
$errors = [];
$values = ['merchant_id' => $s['merchant_id'] ?? '', 'mode' => $s['mode'] ?? 'sandbox', 'is_enabled' => (string)($s['is_enabled'] ?? '0')];
$hasSecret = !empty($s['merchant_secret']);

$defs = [
    'merchant_id' => ['label' => 'Merchant ID', 'maxlen' => 64, 'help' => 'PayHere → Settings → Domains & Credentials.'],
    'mode' => ['label' => 'Mode', 'type' => 'select', 'options' => ['sandbox' => 'Sandbox (test payments)', 'live' => 'Live (real payments)'], 'required' => true],
    'is_enabled' => ['label' => 'Take payments with PayHere', 'type' => 'checkbox'],
];

if (is_post()) {
    [$data, $errors] = validate_fields($defs, array_keys($defs), $_POST);
    if ($data['merchant_id'] !== null && !preg_match('/^[A-Za-z0-9]{3,64}$/', (string)$data['merchant_id'])) $errors['merchant_id'] = 'Use only letters and numbers.';

    $secret = (string)($_POST['merchant_secret'] ?? '');
    $secret = trim($secret);
    if ($secret !== '' && (strlen($secret) > 255 || preg_match('/\s/', $secret))) $errors['merchant_secret'] = 'That doesn\'t look like a merchant secret.';
    $clearSecret = post('clear_secret') === '1';
    $willHaveSecret = $secret !== '' || ($hasSecret && !$clearSecret);
    if ($data['is_enabled'] && (!$data['merchant_id'] || !$willHaveSecret)) $errors['is_enabled'] = 'Add the merchant ID and secret before switching payments on.';

    if (!$errors) {
        $row = ['merchant_id' => $data['merchant_id'], 'mode' => $data['mode'], 'is_enabled' => $data['is_enabled'], 'updated_at' => now()];
        if ($secret !== '') $row['merchant_secret'] = encrypt_secret($secret, payhere_secret_context($pid));
        elseif ($clearSecret) $row['merchant_secret'] = null;
        if ($s) scoped_update('property_payment_settings', (int)$s['id'], $row);
        else scoped_insert('property_payment_settings', $row + ['provider' => 'payhere']);
        log_activity('payments.updated', ['property_id' => $pid, 'meta' => [
            'merchant_id' => $data['merchant_id'], 'mode' => $data['mode'], 'enabled' => (bool)$data['is_enabled'],
            'secret' => $secret !== '' ? 'changed' : ($clearSecret ? 'removed' : 'unchanged'),
        ]]);
        flash('Payment settings saved.');
        redirect('/dashboard/settings/payments');
    }
    $values = array_merge($values, array_intersect_key($_POST, $defs));
}

layout_start('Payments', ['zone' => 'dashboard', 'active' => '/dashboard/settings']);
page_head('Settings', 'Guests pay into your own PayHere account. TDD never holds your money.');
settings_tabs('/dashboard/settings/payments');
if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
?>
<form method="post" action="/dashboard/settings/payments" class="card form narrow-left" autocomplete="off">
  <?= csrf_field() ?>
  <div class="card-head"><h2>PayHere</h2><?= ($s['is_enabled'] ?? 0) ? badge('On · ' . $s['mode'], $s['mode'] === 'live' ? 'ok' : 'warn') : badge('Off') ?></div>
  <?= field('merchant_id', $defs['merchant_id'], $values['merchant_id'], $errors['merchant_id'] ?? null) ?>
  <div class="field<?= isset($errors['merchant_secret']) ? ' has-error' : '' ?>">
    <label for="merchant_secret">Merchant secret <span class="opt"><?= $hasSecret ? 'saved — leave blank to keep it' : 'not saved yet' ?></span></label>
    <input type="password" id="merchant_secret" name="merchant_secret" autocomplete="new-password" placeholder="<?= $hasSecret ? '••••••••••••' : 'Paste the merchant secret' ?>">
    <small class="help">Stored encrypted. Nobody can read it back, including TDD staff.</small>
    <?php if (isset($errors['merchant_secret'])): ?><small class="error"><?= h($errors['merchant_secret']) ?></small><?php endif; ?>
  </div>
  <?php if ($hasSecret): ?><div class="field check"><label><input type="checkbox" name="clear_secret" value="1"> Remove the saved secret</label></div><?php endif; ?>
  <?= field('mode', $defs['mode'], $values['mode'], $errors['mode'] ?? null) ?>
  <?= field('is_enabled', $defs['is_enabled'], $values['is_enabled'], $errors['is_enabled'] ?? null) ?>
  <p class="muted small">Online checkout arrives in a later update. Use Sandbox until you've made a successful test booking.</p>
  <div class="form-actions"><button class="btn pri" type="submit">Save</button></div>
</form>
<?php layout_end();
