<?php
declare(strict_types=1);

// Property-level photo gallery (pool, views, common areas). Shown on the booking page later.
$pid = tenant_id();
if (is_post()) {
    handle_photo_post('property_photos', $pid, []);
    redirect('/dashboard/rooms/gallery');
}
$photos = scoped_rows('property_photos', '1 = 1', [], 'sort_order, id');

layout_start('Property photos', ['zone' => 'dashboard', 'active' => '/dashboard/rooms']);
page_head('Property photos', 'Photos of the whole property: outside, views, pool, common areas.', '<a class="btn ghost" href="/dashboard/rooms">All rooms</a>');
?>
<p class="muted small">Photo storage used by this property: <b><?= h(human_bytes(property_storage_bytes($pid))) ?></b></p>
<section class="card">
  <?php if (can('inventory.edit')): photo_manager('property_photos', $pid, $photos, '/dashboard/rooms/gallery', 'These appear at the top of your booking page.');
  else: ?>
    <ul class="photo-grid"><?php foreach ($photos as $ph): ?><li class="photo"><img src="<?= h(photo_url($pid, $ph['thumb_path'] ?: $ph['path'])) ?>" alt="<?= h($ph['alt'] ?? '') ?>" loading="lazy"></li><?php endforeach; ?></ul>
    <?php if (!$photos): ?><p class="muted">No photos yet.</p><?php endif; ?>
  <?php endif; ?>
</section>
<?php layout_end();
