<?php
declare(strict_types=1);

$perPage = 50;
$page = max(1, (int)query('page', '1'));
$pid = (int)query('property_id');
$action = query('action');
$where = ['1 = 1'];
$args = [];
if ($pid) { $where[] = 'a.property_id = ?'; $args[] = $pid; }
if ($action !== '') { $where[] = 'a.action LIKE ?'; $args[] = addcslashes($action, '%_\\') . '%'; }
$w = implode(' AND ', $where);
$total = (int)val("SELECT COUNT(*) FROM activity_logs a WHERE $w", $args);
$list = rows("SELECT a.*, u.name AS user_name, u.email AS user_email, p.name AS property_name
              FROM activity_logs a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN properties p ON p.id = a.property_id
              WHERE $w ORDER BY a.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $args);
$changedIds = array_flip(activity_changed_ids($list));
$properties = rows('SELECT id, name FROM properties ORDER BY name');
$pages = max(1, (int)ceil($total / $perPage));
$link = fn(int $p) => '/admin/activity?' . http_build_query(array_filter(['property_id' => $pid ?: null, 'action' => $action ?: null, 'page' => $p > 1 ? $p : null]));

layout_start('Activity log', ['zone' => 'admin']);
page_head('Activity log', number_format($total) . ' entries');
?>
<form method="get" action="/admin/activity" class="filters">
  <select name="property_id" aria-label="Property"><option value="">All properties</option>
    <?php foreach ($properties as $p): ?><option value="<?= (int)$p['id'] ?>"<?= $pid === (int)$p['id'] ? ' selected' : '' ?>><?= h($p['name']) ?></option><?php endforeach; ?>
  </select>
  <input type="search" name="action" value="<?= h($action) ?>" placeholder="Action starts with… e.g. auth." aria-label="Action">
  <button class="btn" type="submit">Filter</button>
</form>
<?php if (!$list): ?>
  <div class="card empty"><p>No activity found.</p></div>
<?php else: ?>
<div class="table-wrap card">
<table class="table">
  <thead><tr><th>When</th><th>Action</th><th>Who</th><th>Property</th><th>Details</th><th>IP</th></tr></thead>
  <tbody>
  <?php foreach ($list as $a): ?>
    <tr>
      <td class="nowrap"><?= h(nice_datetime($a['created_at'])) ?></td>
      <td><code><?= h($a['action']) ?></code><?= isset($changedIds[(int)$a['id']]) ? '<br>' . badge('Changed outside the app', 'err') : '' ?></td>
      <td><?= $a['user_name'] ? h($a['user_name']) . '<br><small class="muted">' . h($a['user_email']) . '</small>' : '<span class="muted">—</span>' ?></td>
      <td><?= $a['property_name'] ? '<a href="/admin/properties/' . (int)$a['property_id'] . '">' . h($a['property_name']) . '</a>' : '<span class="muted">—</span>' ?></td>
      <td class="small"><?= $a['entity_type'] ? h($a['entity_type'] . ' #' . $a['entity_id']) . '<br>' : '' ?><?= $a['meta'] ? '<code class="meta">' . h($a['meta']) . '</code>' : '' ?></td>
      <td class="small muted"><?= h($a['ip']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if ($pages > 1): ?>
  <nav class="pager" aria-label="Pages">
    <?php if ($page > 1): ?><a class="btn sm" href="<?= h($link($page - 1)) ?>">← Newer</a><?php endif; ?>
    <span class="muted small">Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?><a class="btn sm" href="<?= h($link($page + 1)) ?>">Older →</a><?php endif; ?>
  </nav>
<?php endif; ?>
<?php endif; ?>
<?php layout_end();
