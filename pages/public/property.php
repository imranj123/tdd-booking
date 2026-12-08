<?php
declare(strict_types=1);

// Public booking page placeholder. The guest booking flow is built in a later session.
$p = $params['property'];
$wa = preg_replace('/\D/', '', (string)$p['whatsapp']);

layout_start($p['name'], ['zone' => 'public', 'property' => $p]);
?>
<section class="public-hero">
  <div class="public-head">
    <?php if ($logo = logo_url($p)): ?><img src="<?= h($logo) ?>" alt="<?= h($p['name']) ?>" class="public-logo"><?php endif; ?>
    <span class="pill">Book · Stay · Explore</span>
    <h1><?= h($p['name']) ?></h1>
    <?php $loc = trim($p['city'] . ', ' . $p['district'], ', '); ?>
    <p class="lead"><?= h(PROPERTY_TYPES[$p['type']] . ($loc !== '' ? ' in ' . $loc : '')) ?></p>
  </div>
  <div class="public-card card">
    <span class="pill accent">Online booking opens soon</span>
    <p>Until then, contact us directly to book your stay.</p>
    <div class="public-actions">
      <?php if ($wa): ?><a class="btn accent" href="https://wa.me/<?= h($wa) ?>" rel="noopener">WhatsApp us</a><?php endif; ?>
      <?php if ($p['phone']): ?><a class="btn" href="tel:<?= h(preg_replace('/[^\d+]/', '', $p['phone'])) ?>">Call <?= h($p['phone']) ?></a><?php endif; ?>
      <?php if ($p['email']): ?><a class="btn ghost" href="mailto:<?= h($p['email']) ?>">Email</a><?php endif; ?>
    </div>
  </div>
</section>
<section class="public-facts">
  <div><b>Check-in</b><span>from <?= h(substr($p['check_in_time'], 0, 5)) ?></span></div>
  <div><b>Check-out</b><span>by <?= h(substr($p['check_out_time'], 0, 5)) ?></span></div>
  <div><b>Location</b><span><?= h(trim($p['city'] . ', ' . $p['country'], ', ')) ?></span></div>
</section>
<?php if ($p['description']): ?><section class="card public-about"><h2>About</h2><p><?= nl2br(h($p['description'])) ?></p></section><?php endif; ?>
<footer class="public-foot">Bookings powered by <b>The Difference Digital</b></footer>
<?php layout_end();
