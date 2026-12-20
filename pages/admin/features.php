<?php
declare(strict_types=1);

if (is_post()) {
    $f = post('feature');
    $mode = post('mode');
    if (!isset(FEATURES[$f], FEATURE_MODES[$mode])) abort(400);
    save_feature($f, $mode, array_filter((array)($_POST['property_ids'] ?? []), 'is_scalar'));
    flash(FEATURES[$f]['name'] . ': ' . lcfirst(FEATURE_MODES[$mode]) . '.');
    redirect('/admin/features');
}
$properties = rows('SELECT id, name FROM properties ORDER BY name');

layout_start('Features', ['zone' => 'admin']);
page_head('Features', 'Try a new feature on one property before switching it on for everyone.');
foreach (FEATURES as $key => $f):
    $mode = feature_mode($key);
    $on = feature_properties($key); ?>
<form method="post" action="/admin/features" class="card form">
  <?= csrf_field() ?><input type="hidden" name="feature" value="<?= h($key) ?>">
  <div class="card-head"><h2><?= h($f['name']) ?></h2><?= badge(['off' => 'Off', 'selected' => 'On for ' . count($on), 'on' => 'On for everyone'][$mode], $mode === 'off' ? '' : 'ok') ?></div>
  <p class="muted"><?= h($f['about']) ?></p>
  <div class="field"><label for="m-<?= h($key) ?>">Who has it</label>
    <select id="m-<?= h($key) ?>" name="mode"><?php foreach (FEATURE_MODES as $m => $l): ?><option value="<?= h($m) ?>"<?= $m === $mode ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <p><b>Chosen properties</b><br><span class="muted small">Used only with "On for chosen properties".</span></p>
  <?php foreach ($properties as $p): ?><div class="field check"><label><input type="checkbox" name="property_ids[]" value="<?= (int)$p['id'] ?>"<?= in_array((int)$p['id'], $on, true) ? ' checked' : '' ?>> <?= h($p['name']) ?></label></div><?php endforeach; ?>
  <div class="form-actions"><button class="btn pri" type="submit">Save</button></div>
</form>
<?php endforeach;
layout_end();
