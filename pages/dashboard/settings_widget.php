<?php
declare(strict_types=1);

// Settings → Website widget: the snippet to paste into the property's own website.
$p = current_property();
$src = app_url('/widget.js');
$inline = '<script src="' . $src . '" data-property="' . $p['slug'] . '" async></script>';
$button = '<script src="' . $src . '" data-property="' . $p['slug'] . '" data-mode="button" data-label="Book now" async></script>';
$link = app_url('/' . $p['slug']);

layout_start('Website widget', ['zone' => 'dashboard', 'active' => '/dashboard/settings']);
page_head('Settings', 'Add booking to your own website. Paste one snippet where you want it to appear.');
settings_tabs('/dashboard/settings/widget');
?>
<section class="card">
  <h2>Search bar</h2>
  <p class="muted small">Shows dates, guests and a "Check availability" button in your colours. Guests land on your booking page with their search filled in.</p>
  <div class="copy-row"><input type="text" readonly value="<?= h($inline) ?>" aria-label="Search bar snippet"><button type="button" class="btn sm" data-copy>Copy</button></div>
</section>
<section class="card">
  <h2>Button only</h2>
  <p class="muted small">A single "Book now" button. Change <code>data-label</code> for different text. Add <code>data-target="_blank"</code> to open in a new tab.</p>
  <div class="copy-row"><input type="text" readonly value="<?= h($button) ?>" aria-label="Button snippet"><button type="button" class="btn sm" data-copy>Copy</button></div>
</section>
<section class="card">
  <h2>Direct link</h2>
  <p class="muted small">For WhatsApp, Instagram or Google Business.</p>
  <div class="copy-row"><input type="text" readonly value="<?= h($link) ?>" aria-label="Booking page link"><button type="button" class="btn sm" data-copy>Copy</button></div>
</section>
<?php layout_end();
