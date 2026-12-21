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
    foreach ($fields as $f => $def) $v[$f] = ($def['type'] ?? '') === 'checkbox' ? (!empty($_POST[$f]) ? 1 : 0) : trim((string)($_POST[$f] ?? ''));
    $errors = validate_growth_settings($v, $fields);
    if (!$errors) {
        $data = [];
        foreach ($fields as $f => $def) $data[$f] = ($def['type'] ?? '') === 'checkbox' ? (int)$v[$f] : ($v[$f] !== '' ? $v[$f] : null);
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
  <?php if (feature_on('direct_perks', $pid)): ?>
  <fieldset><legend>Book direct badge</legend>
    <?= field('direct_badge', $fields['direct_badge'], $v['direct_badge'] ?? '', $errors['direct_badge'] ?? null) ?>
    <?= field('direct_perks', $fields['direct_perks'], $v['direct_perks'] ?? '', $errors['direct_perks'] ?? null) ?>
  </fieldset>
  <?php endif; ?>
  <?php if (feature_on('google_links', $pid)): $gaps = google_listing_gaps($v); ?>
  <fieldset><legend>Google</legend>
    <p class="muted small">Google shows free "Book" links on hotel listings only for booking systems it has approved as partners. Isthoppu is not approved yet, so your property will not appear there yet. This gets your details ready for when it is.</p>
    <?php if ($gaps): ?><p class="small"><b>Still missing:</b></p><ul class="small"><?php foreach ($gaps as $g): ?><li><?= h($g) ?></li><?php endforeach; ?></ul>
    <?php else: ?><p class="small"><?= badge('Ready', 'ok') ?> Your details are complete.</p><?php endif; ?>
    <?= field('google_listing', $fields['google_listing'], (int)($v['google_listing'] ?? 0), null) ?>
    <p class="muted small">Today you can already add your booking page to your Google Business Profile as the website or booking link: <code><?= h(guest_url($p, '/')) ?></code></p>
  </fieldset>
  <?php endif; ?>
  <div class="form-actions"><button class="btn pri" type="submit">Save</button></div>
</form>
<?php layout_end();
