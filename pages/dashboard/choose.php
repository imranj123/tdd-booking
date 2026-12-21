<?php
declare(strict_types=1);

$u = current_user();
$ms = memberships((int)$u['id']);
if (!$ms) redirect($u['is_super_admin'] ? '/admin/properties' : '/dashboard');

layout_start('Choose a property');
?>
<div class="card narrow">
  <p class="eyebrow"><?= BRAND ?></p>
  <h1>Which property?</h1>
  <p class="muted">You're on the team for <?= count($ms) ?> properties. You can switch any time from the top bar.</p>
  <?php if (count(portfolio_properties($u)) >= 2): ?><p><a class="btn" href="/account/portfolio">See all properties together</a></p><?php endif; ?>
  <ul class="choose">
    <?php foreach ($ms as $m): ?>
      <li><form method="post" action="/dashboard/switch"><?= csrf_field() ?><input type="hidden" name="property_id" value="<?= (int)$m['id'] ?>">
        <button type="submit" class="choose-btn"><b><?= h($m['name']) ?></b><span><?= h(ROLE_LABELS[$m['role']]) ?><?= $m['status'] !== 'active' ? ' · ' . h($m['status']) : '' ?></span></button></form></li>
    <?php endforeach; ?>
  </ul>
</div>
<?php layout_end();
