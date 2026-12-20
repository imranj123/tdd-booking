<?php
declare(strict_types=1);

// Payment gateways for this property. Guests pay straight into the property's own accounts.
// Secret keys are encrypted before they touch the database and are never shown again.
$pid = tenant_id();
$gateways = property_gateways();
$errors = [];
$openGateway = query('g');
$posted = [];

if (is_post()) {
    $provider = post('gateway');
    if (!isset(PAYMENT_GATEWAYS[$provider])) abort(400);
    $existing = $gateways[$provider] ?? null;
    $in = [
        'config' => is_array($_POST['config'] ?? null) ? $_POST['config'] : [],
        'secret' => is_array($_POST['secret'] ?? null) ? $_POST['secret'] : [],
        'mode' => post('mode'), 'is_enabled' => post('is_enabled'), 'clear_secrets' => post('clear_secrets') === '1',
    ];
    [$row, $errors, $changed] = validate_gateway($provider, $in, $existing, $pid);
    if (!$errors) {
        if ($existing) scoped_update('property_payment_gateways', (int)$existing['id'], $row);
        else scoped_insert('property_payment_gateways', $row + ['provider' => $provider, 'sort_order' => array_search($provider, array_keys(PAYMENT_GATEWAYS), true), 'created_at' => now()]);
        log_activity('payments.updated', ['property_id' => $pid, 'meta' => [
            'gateway' => $provider, 'mode' => $row['mode'], 'enabled' => (bool)$row['is_enabled'],
            'fields' => array_keys(change_set(gateway_config($existing), gateway_config($row))), // names only: values can be account numbers
            'secrets_changed' => $changed, 'secrets_cleared' => $in['clear_secrets'],
        ]]);
        flash(PAYMENT_GATEWAYS[$provider]['name'] . ' saved.');
        redirect('/dashboard/settings/payments');
    }
    $openGateway = $provider;
    $posted = $in;
}

layout_start('Payments', ['zone' => 'dashboard', 'active' => '/dashboard/settings']);
page_head('Settings', 'Guests pay into your own accounts. ' . BRAND . ' never holds your money.');
settings_tabs('/dashboard/settings/payments');
if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields in ' . h(PAYMENT_GATEWAYS[$openGateway]['name']) . '.</div>';
$enabled = enabled_gateway_names($gateways);
?>
<p class="muted"><?= $enabled ? 'Switched on: <b>' . h(implode(', ', $enabled)) . '</b>. Guests choose one at checkout.' : 'No payment method is switched on yet. You can switch on more than one; guests choose at checkout.' ?></p>
<div class="gateways">
<?php foreach (PAYMENT_GATEWAYS as $key => $g):
    $row = $gateways[$key] ?? null;
    $cfg = $openGateway === $key && $posted ? $posted['config'] : gateway_config($row);
    $saved = gateway_saved_secret_keys($row);
    $on = $openGateway === $key && $posted ? in_array($posted['is_enabled'], ['1', 'on'], true) : (bool)($row['is_enabled'] ?? false);
    $mode = $openGateway === $key && $posted ? $posted['mode'] : ($row['mode'] ?? 'sandbox');
?>
  <details class="card gateway" id="g-<?= h($key) ?>"<?= $openGateway === $key ? ' open' : '' ?>>
    <summary>
      <span class="gw-name"><b><?= h($g['name']) ?></b><?= empty($g['checkout']) ? ' ' . badge('Checkout coming later') : '' ?><small class="muted"><?= h($g['about']) ?></small></span>
      <?php if ($row && $row['is_enabled']): ?><?= badge($g['modes'] && $row['mode'] === 'sandbox' ? 'On · test' : 'On', $g['modes'] && $row['mode'] === 'sandbox' ? 'warn' : 'ok') ?><?php elseif ($row): ?><?= badge('Off') ?><?php else: ?><?= badge('Not set up') ?><?php endif; ?>
    </summary>
    <form method="post" action="/dashboard/settings/payments?g=<?= h($key) ?>" class="form" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="gateway" value="<?= h($key) ?>">
      <div class="grid-2">
      <?php foreach ($g['fields'] as $fk => $f):
          $err = $openGateway === $key ? ($errors[$fk] ?? null) : null;
          if (!empty($f['secret'])):
              $has = in_array($fk, $saved, true); ?>
        <div class="field<?= $err ? ' has-error' : '' ?>">
          <label for="<?= h("$key-$fk") ?>"><?= h($f['label']) ?> <span class="opt"><?= $has ? 'saved — leave blank to keep' : (empty($f['required']) ? 'optional' : 'not saved yet') ?></span></label>
          <input type="password" id="<?= h("$key-$fk") ?>" name="secret[<?= h($fk) ?>]" autocomplete="new-password" placeholder="<?= $has ? '••••••••••••' : '' ?>">
          <?php if (isset($f['help'])): ?><small class="help"><?= h($f['help']) ?></small><?php endif; ?>
          <?php if ($err): ?><small class="error"><?= h($err) ?></small><?php endif; ?>
        </div>
      <?php else: ?>
        <?= field("config[$fk]", ['id' => "$key-$fk", 'label' => $f['label'], 'type' => $f['type'] ?? 'text', 'required' => false, 'help' => $f['help'] ?? null, 'maxlen' => $f['maxlen'] ?? 255] + (empty($f['required']) ? [] : ['placeholder' => 'Required to switch on']), $cfg[$fk] ?? null, $err) ?>
      <?php endif; endforeach; ?>
      </div>
      <?php if (!empty($g['webhook'])): ?>
        <div class="field"><label for="<?= h("$key-webhook") ?>">Webhook address</label>
          <div class="copy-row"><input type="text" id="<?= h("$key-webhook") ?>" value="<?= h(app_url(str_replace('{property}', (string)$pid, $g['webhook']))) ?>" readonly><button type="button" class="btn sm" data-copy>Copy</button></div>
          <small class="help"><?= h($g['webhook_help']) ?></small></div>
      <?php endif; ?>
      <?php if ($g['modes']): ?>
        <?= field('mode', ['id' => "$key-mode", 'label' => 'Mode', 'type' => 'select', 'options' => ['sandbox' => 'Test (sandbox) — no real money', 'live' => 'Live — real payments'], 'required' => true], $mode, $openGateway === $key ? ($errors['mode'] ?? null) : null) ?>
      <?php endif; ?>
      <?= field('is_enabled', ['id' => "$key-enabled", 'label' => 'Offer ' . $g['name'] . ' to guests', 'type' => 'checkbox'], $on ? '1' : '0') ?>
      <?php if ($saved): ?><div class="field check"><label><input type="checkbox" name="clear_secrets" value="1"> Delete the saved secret keys</label></div><?php endif; ?>
      <p class="muted small"><?= !empty($g['manual']) ? 'Shown to guests with their booking reference.' : 'Secret keys are stored encrypted. Nobody can read them back, including ' . BRAND . ' staff.' . (empty($g['checkout']) ? ' Online checkout arrives in a later update.' : '') ?></p>
      <div class="form-actions"><button class="btn pri" type="submit">Save <?= h($g['name']) ?></button></div>
    </form>
  </details>
<?php endforeach; ?>
</div>
<?php layout_end();
