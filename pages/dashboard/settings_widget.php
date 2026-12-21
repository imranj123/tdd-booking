<?php
declare(strict_types=1);

// Settings → Website widget: the snippet to paste into the property's own website.
$p = current_property();
$src = app_url('/widget.js');
$inline = '<script src="' . $src . '" data-property="' . $p['slug'] . '" async></script>';
$button = '<script src="' . $src . '" data-property="' . $p['slug'] . '" data-mode="button" data-label="Book now" async></script>';
$link = app_url('/' . $p['slug']);
$origin = rtrim(app_url(), '/');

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
<?php if (feature_on('widget_popup', (int)$p['id'])): $popup = '<script src="' . $src . '" data-property="' . $p['slug'] . '" data-target="popup" async></script>'; ?>
<section class="card">
  <h2>Booking pop-up</h2>
  <p class="muted small">The search bar opens your booking page in a pop-up on top of your own website, so guests never leave it. Add <code>data-mode="button"</code> for a button instead. Payment opens in the full window, because payment pages can't run inside a pop-up. Browsers that block pop-up bookings (some Safari settings) offer the guest a new tab instead.</p>
  <div class="copy-row"><input type="text" readonly value="<?= h($popup) ?>" aria-label="Pop-up snippet"><button type="button" class="btn sm" data-copy>Copy</button></div>
</section>
<?php endif; ?>
<section class="card">
  <h2>WordPress plugin</h2>
  <p class="muted small">For WordPress sites: install the plugin once, then add the search bar, a button or a link with a shortcode. No code to paste.</p>
  <p><a class="btn sm" href="/assets/downloads/isthoppu-booking.zip" download>Download plugin (.zip)</a></p>
  <ol class="small">
    <li>In WordPress: Plugins → Add New → Upload Plugin, choose the file, then Install and Activate.</li>
    <li>Settings → Isthoppu: enter your property address <code><?= h($p['slug']) ?></code><?= $origin !== 'https://app.isthoppu.lk' ? ' and Isthoppu address <code>' . h($origin) . '</code>' : '' ?>, then Save.</li>
    <li>Add <code>[isthoppu_search]</code>, <code>[isthoppu_button label="Book now"]</code> or <code>[isthoppu_link]Book your stay[/isthoppu_link]</code> to any page, post or Shortcode block.</li>
  </ol>
</section>
<section class="card">
  <h2>Direct link</h2>
  <p class="muted small">For WhatsApp, Instagram or Google Business.</p>
  <div class="copy-row"><input type="text" readonly value="<?= h($link) ?>" aria-label="Booking page link"><button type="button" class="btn sm" data-copy>Copy</button></div>
</section>
<?php layout_end();
