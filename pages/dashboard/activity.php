<?php
declare(strict_types=1);

// Who changed what on this property (route: feature owner_activity_log, perm activity.view).
$pid = tenant_id();
$group = isset(ACTIVITY_GROUPS[query('show')]) ? query('show') : '';
$page = max(1, (int)query('page', '1'));
$perPage = 50;
$labels = owner_activity_actions($group);
$in = implode(', ', array_fill(0, count($labels), '?'));
$list = rows("SELECT a.*, u.name AS user_name, u.is_super_admin, pu.id AS membership_id FROM activity_logs a LEFT JOIN users u ON u.id = a.user_id
    LEFT JOIN property_users pu ON pu.user_id = a.user_id AND pu.property_id = a.property_id
    WHERE a.property_id = ? AND a.action IN ($in) ORDER BY a.id DESC LIMIT " . ($perPage + 1) . ' OFFSET ' . (($page - 1) * $perPage), [$pid, ...array_keys($labels)]);
$more = count($list) > $perPage;
$list = array_slice($list, 0, $perPage);
$link = fn(int $n) => '/dashboard/activity?' . http_build_query(array_filter(['show' => $group, 'page' => $n > 1 ? $n : null]));
$who = fn(array $a): string => !$a['user_name'] ? 'Guest or system' : ($a['is_super_admin'] && !$a['membership_id'] ? BRAND . ' support' : $a['user_name']);

layout_start('Activity', ['zone' => 'dashboard']);
page_head('Activity', 'Who changed what, newest first.');
?>
<nav class="tabs" aria-label="Show">
  <a href="/dashboard/activity"<?= $group === '' ? ' class="on" aria-current="page"' : '' ?>>All</a>
  <?php foreach (ACTIVITY_GROUPS as $k => $g): ?><a href="/dashboard/activity?show=<?= h($k) ?>"<?= $group === $k ? ' class="on" aria-current="page"' : '' ?>><?= h($g['name']) ?></a><?php endforeach; ?>
</nav>
<?php if (!$list): ?><div class="card empty"><p>Nothing here yet.</p></div><?php else: ?>
<div class="table-wrap card"><table class="table">
  <thead><tr><th>When</th><th>What</th><th>Who</th><th>Details</th></tr></thead>
  <tbody><?php foreach ($list as $a): ?>
    <tr><td class="nowrap"><?= h(nice_datetime($a['created_at'])) ?></td>
      <td><?php if ($a['entity_type'] === 'booking' && $a['entity_id']): ?><a href="/dashboard/bookings/<?= (int)$a['entity_id'] ?>"><?= h($labels[$a['action']]) ?></a><?php else: ?><?= h($labels[$a['action']]) ?><?php endif; ?></td>
      <td><?= h($who($a)) ?></td><td class="small"><?= implode('<br>', array_map('h', activity_details($a))) ?></td></tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; if ($page > 1 || $more): ?>
<nav class="pager" aria-label="Pages">
  <?php if ($page > 1): ?><a class="btn sm" href="<?= h($link($page - 1)) ?>">← Newer</a><?php endif; ?>
  <span class="muted small">Page <?= $page ?></span>
  <?php if ($more): ?><a class="btn sm" href="<?= h($link($page + 1)) ?>">Older →</a><?php endif; ?>
</nav>
<?php endif;
layout_end();
