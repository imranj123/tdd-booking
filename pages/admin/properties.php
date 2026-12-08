<?php
declare(strict_types=1);

$s = query('q');
$status = query('status');
$where = ['1 = 1'];
$args = [];
if ($s !== '') { $where[] = '(p.name LIKE ? OR p.slug LIKE ? OR p.city LIKE ?)'; $like = '%' . addcslashes($s, '%_\\') . '%'; array_push($args, $like, $like, $like); }
if (isset(PROPERTY_STATUSES[$status])) { $where[] = 'p.status = ?'; $args[] = $status; }
$list = rows('SELECT p.*, pl.name AS plan_name,
                (SELECT COUNT(*) FROM property_users pu WHERE pu.property_id = p.id) AS members,
                (SELECT COUNT(*) FROM units un WHERE un.property_id = p.id) AS unit_count
              FROM properties p LEFT JOIN plans pl ON pl.id = p.plan_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY p.name', $args);

layout_start('Properties', ['zone' => 'admin']);
page_head('Properties', count($list) . ' shown', '<a class="btn pri" href="/admin/properties/new">New property</a>');
?>
<form method="get" action="/admin/properties" class="filters">
  <input type="search" name="q" value="<?= h($s) ?>" placeholder="Search name, slug or city" aria-label="Search">
  <select name="status" aria-label="Status"><option value="">All statuses</option>
    <?php foreach (PROPERTY_STATUSES as $k => $l): ?><option value="<?= h($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
  </select>
  <button class="btn" type="submit">Filter</button>
</form>
<?php if (!$list): ?>
  <div class="card empty"><p>No properties<?= $s !== '' || $status !== '' ? ' match' : ' yet' ?>.</p></div>
<?php else: ?>
<div class="table-wrap card">
<table class="table">
  <thead><tr><th>Property</th><th>Type</th><th>Location</th><th>Status</th><th>Plan</th><th class="num">Units</th><th class="num">Team</th></tr></thead>
  <tbody>
  <?php foreach ($list as $p): ?>
    <tr>
      <td><a href="/admin/properties/<?= (int)$p['id'] ?>"><b><?= h($p['name']) ?></b></a><br><small class="muted">/<?= h($p['slug']) ?></small></td>
      <td><?= h(PROPERTY_TYPES[$p['type']]) ?></td>
      <td><?= h(trim($p['city'] . ', ' . $p['district'], ', ')) ?></td>
      <td><?= status_badge($p['status']) ?></td>
      <td><?= h($p['plan_name'] ?? '—') ?></td>
      <td class="num"><?= (int)$p['unit_count'] ?></td>
      <td class="num"><?= (int)$p['members'] ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php layout_end();
