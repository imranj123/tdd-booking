<?php
declare(strict_types=1);

$plans = rows('SELECT pl.*, (SELECT COUNT(*) FROM properties p WHERE p.plan_id = pl.id) AS used_by FROM plans pl ORDER BY pl.is_active DESC, pl.name');

layout_start('Plans', ['zone' => 'admin']);
page_head('Plans', 'How TDD bills each property. Every booking records its value, so either model works later.', '<a class="btn pri" href="/admin/plans/new">New plan</a>');
?>
<?php if (!$plans): ?>
  <div class="card empty"><p>No plans yet. Billing is still undecided, so properties can stay on "No plan" for now.</p><p><a class="btn" href="/admin/plans/new">Create a plan</a></p></div>
<?php else: ?>
<div class="table-wrap card">
<table class="table">
  <thead><tr><th>Plan</th><th>Billing</th><th>Price</th><th class="num">Max units</th><th class="num">Properties</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($plans as $pl): ?>
    <tr>
      <td><a href="/admin/plans/<?= (int)$pl['id'] ?>/edit"><b><?= h($pl['name']) ?></b></a></td>
      <td><?= h(BILLING_TYPES[$pl['billing_type']]) ?></td>
      <td><?= h(plan_summary($pl)) ?></td>
      <td class="num"><?= $pl['max_units'] === null ? '∞' : (int)$pl['max_units'] ?></td>
      <td class="num"><?= (int)$pl['used_by'] ?></td>
      <td><?= $pl['is_active'] ? badge('Active', 'ok') : badge('Inactive') ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php layout_end();
