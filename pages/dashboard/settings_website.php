<?php
declare(strict_types=1);

// Guest website: languages, display currencies, SEO texts, video, analytics IDs.
$p = current_property();
$pid = tenant_id();
$errors = [];
$v = $p;
if (is_post()) {
    $langs = array_values(array_intersect(array_keys(LANGUAGES), (array)($_POST['languages'] ?? [])));
    $curs = array_values(array_intersect(array_keys(DISPLAY_CURRENCIES), (array)($_POST['display_currencies'] ?? [])));
    $v = array_merge($p, array_map(fn($x) => is_string($x) ? trim($x) : '', array_intersect_key($_POST, array_flip(['seo_title', 'seo_description', 'video_url', 'ga4_id', 'meta_pixel_id']))));
    if (mb_strlen($v['seo_title']) > 160) $errors['seo_title'] = 'Keep it under 160 characters.';
    if (mb_strlen($v['seo_description']) > 300) $errors['seo_description'] = 'Keep it under 300 characters.';
    if ($v['video_url'] !== '' && !video_embed_url($v['video_url'])) $errors['video_url'] = 'Paste a YouTube or Vimeo link.';
    $v['ga4_id'] = strtoupper($v['ga4_id']);
    if ($v['ga4_id'] !== '' && !valid_ga4_id($v['ga4_id'])) $errors['ga4_id'] = 'A GA4 measurement ID looks like G-ABC123XYZ.';
    if ($v['meta_pixel_id'] !== '' && !valid_pixel_id($v['meta_pixel_id'])) $errors['meta_pixel_id'] = 'A Meta Pixel ID is a number, e.g. 123456789012345.';
    if (!$errors) {
        $data = ['languages' => implode(',', array_unique(array_merge(['en'], $langs))), 'display_currencies' => implode(',', $curs)];
        foreach (['seo_title', 'seo_description', 'video_url', 'ga4_id', 'meta_pixel_id'] as $f) $data[$f] = $v[$f] !== '' ? $v[$f] : null;
        update_current_property($data);
        log_activity('settings.updated', ['property_id' => $pid, 'entity_type' => 'property', 'entity_id' => $pid, 'meta' => ['section' => 'Website & SEO', 'fields' => array_keys(array_filter($data, fn($x, $k) => (string)$x !== (string)$p[$k], ARRAY_FILTER_USE_BOTH))]]);
        flash('Saved.');
        redirect('/dashboard/settings/website');
    }
    $v['languages'] = implode(',', $langs);
    $v['display_currencies'] = implode(',', $curs);
}
$onL = property_languages($v);
$onC = array_map('trim', explode(',', (string)$v['display_currencies']));
$site = guest_url($p, '/');
layout_start('Website & SEO', ['zone' => 'dashboard', 'active' => '/dashboard/settings']);
page_head('Settings', 'How your booking site looks to guests, Google and social media.');
settings_tabs('/dashboard/settings/website');
if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
?>
<form method="post" action="/dashboard/settings/website" class="card form">
  <?= csrf_field() ?>
  <fieldset><legend>Languages on your booking site</legend>
    <p class="muted small">Guests see their browser's language when you offer it, and can switch. Translate your own texts under <a href="/dashboard/settings/translations">Translations</a>; anything not translated shows in English.</p>
    <div class="check-grid"><?php foreach (LANGUAGES as $k => $l): ?><label class="check-pill"><input type="checkbox" name="languages[]" value="<?= h($k) ?>"<?= in_array($k, $onL, true) ? ' checked' : '' ?><?= $k === 'en' ? ' disabled' : '' ?>> <span><?= h($l) ?></span></label><?php endforeach; ?></div>
  </fieldset>
  <fieldset><legend>Show prices also in</legend>
    <p class="muted small">Converted prices are shown as "approx." with daily exchange rates. Guests are always charged in <?= h($p['currency']) ?>. To charge in another currency (for example USD), change the currency under Property details; PayHere supports LKR and USD.</p>
    <div class="check-grid"><?php foreach (DISPLAY_CURRENCIES as $k => $l): if ($k === $p['currency']) continue; ?><label class="check-pill"><input type="checkbox" name="display_currencies[]" value="<?= h($k) ?>"<?= in_array($k, $onC, true) ? ' checked' : '' ?>> <span><?= h($k) ?> · <?= h($l) ?></span></label><?php endforeach; ?></div>
  </fieldset>
  <fieldset><legend>Google &amp; sharing</legend>
    <?= field('seo_title', ['label' => 'Page title', 'maxlen' => 160, 'placeholder' => $p['name'] . ' · Book direct', 'help' => 'Shown in Google results and when the link is shared. Leave empty for the default.'], $v['seo_title'] ?? '', $errors['seo_title'] ?? null) ?>
    <?= field('seo_description', ['label' => 'Description', 'type' => 'textarea', 'rows' => 2, 'maxlen' => 300, 'help' => 'About 150 characters. Leave empty to use the start of your property description.'], $v['seo_description'] ?? '', $errors['seo_description'] ?? null) ?>
    <p class="muted small">Your site: <a href="<?= h($site) ?>" target="_blank" rel="noopener"><?= h($site) ?></a> · <a href="<?= h(guest_url($p, '/sitemap.xml')) ?>" target="_blank" rel="noopener">sitemap.xml</a>. The first gallery photo is used as the share image.</p>
  </fieldset>
  <?= field('video_url', ['label' => 'Property video (YouTube or Vimeo link)', 'maxlen' => 255, 'placeholder' => 'https://youtu.be/…'], $v['video_url'] ?? '', $errors['video_url'] ?? null) ?>
  <fieldset><legend>Analytics</legend>
    <div class="grid-2">
      <?= field('ga4_id', ['label' => 'Google Analytics 4 measurement ID', 'maxlen' => 30, 'placeholder' => 'G-XXXXXXXXXX'], $v['ga4_id'] ?? '', $errors['ga4_id'] ?? null) ?>
      <?= field('meta_pixel_id', ['label' => 'Meta Pixel ID', 'maxlen' => 30, 'placeholder' => '123456789012345'], $v['meta_pixel_id'] ?? '', $errors['meta_pixel_id'] ?? null) ?>
    </div>
    <p class="muted small">We send view_item, begin_checkout, add_payment_info and purchase (with value and currency, once per confirmed booking).</p>
  </fieldset>
  <div class="form-actions"><button class="btn pri" type="submit">Save</button></div>
</form>
<?php layout_end();
