<?php
declare(strict_types=1);

// Room types list. Everyone can view; owners and managers can reorder (route post_perm = inventory.edit).
$pid = tenant_id();
$p = current_property();
$edit = can('inventory.edit');

if (is_post()) {
    if (post('do') === 'reorder') {
        $ids = $_POST['order'] ?? [];
        if (is_array($ids) && $ids) {
            save_order('room_types', $pid, $ids);
        } elseif (($id = (int)post('id')) && in_array(post('dir'), ['up', 'down'], true)) {
            $list = array_map('intval', array_column(scoped_rows('room_types', 'is_active = 1', [], 'sort_order, id'), 'id'));
            $i = array_search($id, $list, true);
            $j = $i === false ? false : (post('dir') === 'up' ? $i - 1 : $i + 1);
            if ($j !== false && isset($list[$j])) { [$list[$i], $list[$j]] = [$list[$j], $list[$i]]; save_order('room_types', $pid, $list); }
        }
        flash('Order saved.');
    }
    redirect('/dashboard/rooms');
}

$showArchived = query('archived') === '1';
$types = rows("SELECT rt.*,
        (SELECT COUNT(*) FROM units u WHERE u.property_id = rt.property_id AND u.room_type_id = rt.id AND u.status = 'active') AS active_units,
        (SELECT COUNT(*) FROM units u WHERE u.property_id = rt.property_id AND u.room_type_id = rt.id) AS all_units,
        (SELECT COALESCE(thumb_path, path) FROM room_type_photos ph WHERE ph.property_id = rt.property_id AND ph.room_type_id = rt.id ORDER BY sort_order, id LIMIT 1) AS cover
    FROM room_types rt WHERE rt.property_id = ? AND rt.is_active = ? ORDER BY rt.sort_order, rt.id", [$pid, $showArchived ? 0 : 1]);
$archivedCount = scoped_count('room_types', 'is_active = 0');
$galleryCount = scoped_count('property_photos');

layout_start('Rooms', ['zone' => 'dashboard']);
page_head('Rooms', 'Room types are what guests book. Units are the actual rooms of each type.',
    ($edit ? '<a class="btn" href="/dashboard/rooms/gallery">Property photos (' . $galleryCount . ')</a> <a class="btn pri" href="/dashboard/rooms/new">Add room type</a>' : ''));
?>
<nav class="tabs" aria-label="Room types">
  <a href="/dashboard/rooms"<?= $showArchived ? '' : ' class="on" aria-current="page"' ?>>Active</a>
  <a href="/dashboard/rooms?archived=1"<?= $showArchived ? ' class="on" aria-current="page"' : '' ?>>Archived (<?= $archivedCount ?>)</a>
</nav>
<?php if (!$types): ?>
  <div class="card empty"><p><?= $showArchived ? 'No archived room types.' : 'No room types yet.' ?></p>
    <?php if ($edit && !$showArchived): ?><p><a class="btn pri" href="/dashboard/rooms/new">Add your first room type</a></p><?php endif; ?></div>
<?php else: ?>
  <ul class="room-list"<?= $edit && !$showArchived ? ' data-sortable data-sort-form="sort-rooms"' : '' ?>>
  <?php foreach ($types as $i => $rt): ?>
    <li class="room card"<?= $edit && !$showArchived ? ' draggable="true"' : '' ?> data-id="<?= (int)$rt['id'] ?>">
      <?php if ($edit && !$showArchived): ?><span class="drag" aria-hidden="true" title="Drag to reorder">⋮⋮</span><?php endif; ?>
      <div class="room-thumb"><?php if ($u = photo_url($pid, $rt['cover'])): ?><img src="<?= h($u) ?>" alt="" loading="lazy"><?php else: ?><span><?= icon('bed') ?></span><?php endif; ?></div>
      <div class="grow">
        <a href="/dashboard/rooms/<?= (int)$rt['id'] ?>"><b><?= h($rt['name']) ?></b></a>
        <p class="muted small"><?= (int)$rt['active_units'] ?> active unit<?= (int)$rt['active_units'] === 1 ? '' : 's' ?><?= $rt['all_units'] > $rt['active_units'] ? ' · ' . ($rt['all_units'] - $rt['active_units']) . ' not active' : '' ?>
          · up to <?= (int)$rt['max_occupancy'] ?> guests<?= $rt['bed_config'] ? ' · ' . h($rt['bed_config']) : '' ?></p>
      </div>
      <div class="room-rate"><b><?= h(money($rt['base_rate'], $p['currency'])) ?></b><small class="muted">base / night</small></div>
      <?php if ($edit && !$showArchived): ?>
        <div class="updown">
          <?php foreach (['up' => '↑', 'down' => '↓'] as $dir => $arrow): if (($dir === 'up' && $i === 0) || ($dir === 'down' && $i === count($types) - 1)) continue; ?>
            <form method="post" action="/dashboard/rooms"><?= csrf_field() ?><input type="hidden" name="do" value="reorder"><input type="hidden" name="id" value="<?= (int)$rt['id'] ?>"><input type="hidden" name="dir" value="<?= $dir ?>"><button class="icon-btn" type="submit" aria-label="Move <?= h($rt['name']) ?> <?= $dir ?>"><?= $arrow ?></button></form>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
  <form method="post" action="/dashboard/rooms" id="sort-rooms" hidden><?= csrf_field() ?><input type="hidden" name="do" value="reorder"></form>
<?php endif; ?>
<?php layout_end();
