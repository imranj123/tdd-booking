<?php
declare(strict_types=1);

if (is_post()) {
    $f = post('feature');
    // A mode button sends `mode`; ticking a property (saved at once by app.js) sends only `mode_default`.
    $mode = post('mode') !== '' ? post('mode') : post('mode_default');
    if (!isset(FEATURES[$f], FEATURE_MODES[$mode])) abort(400);
    save_feature($f, $mode, array_filter((array)($_POST['property_ids'] ?? []), 'is_scalar'));
    flash(FEATURES[$f]['name'] . ': ' . lcfirst(FEATURE_MODES[$mode]) . '.');
    redirect('/admin/features#f-' . $f);
}
$properties = rows('SELECT id, name, slug FROM properties ORDER BY name');

layout_start('Features', ['zone' => 'admin']);
page_head('Features', 'Try a new feature on one property before switching it on for everyone.');
// Shown by app.js: without JavaScript the box would do nothing.
echo '<div class="feature-search" data-feature-search hidden><label class="sr-only" for="feature_q">Search features</label>'
    . '<input type="search" id="feature_q" placeholder="Search features" autocomplete="off" spellcheck="false"><span class="muted small" role="status"></span></div>';
echo '<div class="feature-grid">';
foreach (FEATURES as $key => $f):
    $mode = feature_mode($key);
    $on = feature_properties($key); ?>
<form method="post" action="/admin/features" class="card form feature-card" id="f-<?= h($key) ?>" data-autosave>
  <?= csrf_field() ?><input type="hidden" name="feature" value="<?= h($key) ?>"><input type="hidden" name="mode_default" value="<?= h($mode) ?>">
  <div class="card-head"><h2><?= h($f['name']) ?></h2></div>
  <p class="muted"><?= h($f['about']) ?></p>
  <div class="seg" role="group" aria-label="Who has <?= h($f['name']) ?>">
    <?php foreach (['off' => 'Off', 'selected' => 'Chosen properties', 'on' => 'Everyone'] as $m => $l): ?>
    <button type="submit" name="mode" value="<?= h($m) ?>" class="seg-btn<?= $m === $mode ? ' on seg-' . h($m) : '' ?>" aria-pressed="<?= $m === $mode ? 'true' : 'false' ?>"><?= h($l) ?><?= $m === 'selected' && $mode === 'selected' ? ' (' . count($on) . ')' : '' ?></button>
    <?php endforeach; ?>
  </div>
  <details class="feature-props"<?= $mode === 'selected' ? ' open' : '' ?>><summary>Choose properties<?= $on ? ' · ' . count($on) . ' ticked' : '' ?></summary>
    <p class="muted small">Ticking a property saves at once and switches this feature to "Chosen properties".</p>
    <?php foreach ($properties as $p): ?><div class="field check"><label><input type="checkbox" name="property_ids[]" value="<?= (int)$p['id'] ?>"<?= in_array((int)$p['id'], $on, true) ? ' checked' : '' ?>> <?= h($p['name']) ?> <span class="muted small">/<?= h($p['slug']) ?></span></label></div><?php endforeach; ?>
    <noscript><button class="btn ghost small" type="submit" name="mode" value="selected">Save chosen properties</button></noscript>
  </details>
</form>
<?php endforeach;
echo '</div>';
layout_end();
