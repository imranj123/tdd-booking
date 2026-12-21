<?php
declare(strict_types=1);

// Settings → Reviews & offers (Phase 8). Each section shows only when its feature is on for this property.
$p = current_property();
$pid = tenant_id();
if (!growth_settings_on($pid)) abort(404);
$errors = [];
$v = $p;
$fields = growth_setting_fields($pid);
if (is_post()) {
    foreach ($fields as $f => $def) $v[$f] = trim((string)($_POST[$f] ?? ''));
    $errors = validate_growth_settings($v, $fields);
    if (!$errors) {
        $data = [];
        foreach ($fields as $f => $def) $data[$f] = $v[$f] !== '' ? $v[$f] : null;
        update_current_property($data);
        log_activity('settings.updated', ['property_id' => $pid, 'entity_type' => 'property', 'entity_id' => $pid, 'meta' => ['section' => 'Reviews & offers', 'fields' => array_keys(change_set($p, $data)), 'changes' => change_set($p, $data)]]);
        flash('Saved.');
        redirect('/dashboard/settings/growth');
    }
}
layout_start('Reviews & offers', ['zone' => 'dashboard', 'active' => '/dashboard/settings']);
page_head('Settings', 'Get more reviews and more direct bookings.');
settings_tabs('/dashboard/settings/growth');
if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
?>
<form method="post" action="/dashboard/settings/growth" class="card form">
  <?= csrf_field() ?>
  <?php if (feature_on('review_requests', $pid)): [$asked, $clicked] = review_stats($pid); ?>
  <fieldset><legend>Guest reviews</legend>
    <p class="muted small">After their stay, guests see a "Leave a review" button on their booking page and in the after-stay email (switch that email on under Guest emails). It opens the link below.
      Last 90 days: <?= $asked ?> stays ended, <?= $clicked ?> guests opened the review link.</p>
    <?= field('review_url', $fields['review_url'], $v['review_url'] ?? '', $errors['review_url'] ?? null) ?>
  </fieldset>
  <?php endif; ?>
  <div class="form-actions"><button class="btn pri" type="submit">Save</button></div>
</form>
<?php layout_end();
