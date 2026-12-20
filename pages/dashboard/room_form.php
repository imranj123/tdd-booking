<?php
declare(strict_types=1);

// One room type: details, amenities, units and photos. /dashboard/rooms/new creates one.
$pid = tenant_id();
$p = current_property();
$edit = can('inventory.edit');
$id = isset($params['id']) ? (int)$params['id'] : null;
$rt = $id ? scoped_find('room_types', $id) : null;
if ($id && !$rt) abort(404);
$self = $rt ? '/dashboard/rooms/' . $rt['id'] : '/dashboard/rooms/new';

$values = $rt ?? ['max_adults' => 2, 'max_children' => 0, 'max_occupancy' => 2, 'base_occupancy' => 2];
$errors = [];
$unitError = null;
$pendingUnit = null; // unit status change waiting for confirmation

if (is_post()) {
    $do = post('do', 'save');

    if ($do === 'save') {
        [$data, $errors] = validate_room_type($pid, $_POST, $rt ? (int)$rt['id'] : null);
        if (!$errors) {
            if ($rt) {
                scoped_update('room_types', (int)$rt['id'], $data);
                $rateFields = ['base_rate', 'extra_adult_rate', 'extra_child_rate'];
                $changes = [];
                foreach ($rateFields as $f) if ((string)$rt[$f] !== (string)$data[$f]) $changes[$f] = ['from' => $rt[$f], 'to' => $data[$f]];
                log_activity($changes ? 'rates.base_changed' : 'room_type.updated', ['property_id' => $pid, 'entity_type' => 'room_type', 'entity_id' => (int)$rt['id'], 'meta' => ['name' => $data['name']] + $changes + ['changes' => array_diff_key(change_set($rt, $data), array_flip($rateFields))]]);
                flash('Saved.');
                redirect($self);
            }
            $data['sort_order'] = (int)val('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM room_types WHERE property_id = ?', [$pid]);
            $newId = scoped_insert('room_types', $data + ['is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            log_activity('room_type.created', ['property_id' => $pid, 'entity_type' => 'room_type', 'entity_id' => $newId, 'meta' => ['name' => $data['name'], 'base_rate' => $data['base_rate']]]);
            flash('Room type added. Now add its units (the actual rooms) below.');
            redirect('/dashboard/rooms/' . $newId);
        }
        $values = array_merge($values, array_intersect_key($_POST, room_type_defs()));
    } elseif (!$rt) {
        abort(404);
    } elseif ($do === 'archive') {
        $n = future_bookings_for_room_type($pid, (int)$rt['id']);
        if ($n > 0) {
            flash("You can't archive {$rt['name']}: it has $n upcoming confirmed booking" . ($n === 1 ? '' : 's') . '. Move or cancel ' . ($n === 1 ? 'it' : 'them') . ' first.', 'err');
        } else {
            scoped_update('room_types', (int)$rt['id'], ['is_active' => 0]);
            log_activity('room_type.archived', ['property_id' => $pid, 'entity_type' => 'room_type', 'entity_id' => (int)$rt['id'], 'meta' => ['name' => $rt['name']]]);
            flash("{$rt['name']} is archived. Guests can no longer book it.");
        }
        redirect($self);
    } elseif ($do === 'restore') {
        scoped_update('room_types', (int)$rt['id'], ['is_active' => 1]);
        log_activity('room_type.restored', ['property_id' => $pid, 'entity_type' => 'room_type', 'entity_id' => (int)$rt['id']]);
        flash('Restored.');
        redirect($self);
    } elseif ($do === 'amenities') {
        $ids = $_POST['amenities'] ?? [];
        set_room_type_amenities($pid, (int)$rt['id'], is_array($ids) ? $ids : []);
        log_activity('room_type.amenities', ['property_id' => $pid, 'entity_type' => 'room_type', 'entity_id' => (int)$rt['id']]);
        flash('Amenities saved.');
        redirect($self . '#amenities');
    } elseif ($do === 'unit_add' || $do === 'unit_save') {
        $unit = $do === 'unit_save' ? scoped_find('units', (int)post('unit_id')) : null;
        if ($do === 'unit_save' && (!$unit || (int)$unit['room_type_id'] !== (int)$rt['id'])) abort(404);
        $name = post('name');
        $status = post('status', 'active');
        if ($name === '' || mb_strlen($name) > 100) $unitError = 'Give the unit a name or number (up to 100 characters).';
        elseif (!isset(UNIT_STATUSES[$status])) $unitError = 'Choose a status.';
        elseif (val('SELECT id FROM units WHERE property_id = ? AND name = ? AND id <> ?', [$pid, $name, $unit['id'] ?? 0])) $unitError = "Another unit is already called \"$name\".";
        if (!$unitError && $unit && $status !== 'active' && $unit['status'] === 'active' && post('confirm') !== '1'
            && ($n = future_bookings_for_unit($pid, (int)$unit['id'])) > 0) {
            $pendingUnit = ['unit' => $unit, 'name' => $name, 'status' => $status, 'count' => $n];
        }
        if (!$unitError && !$pendingUnit) {
            if ($unit) {
                scoped_update('units', (int)$unit['id'], ['name' => $name, 'status' => $status]);
                log_activity('unit.updated', ['property_id' => $pid, 'entity_type' => 'unit', 'entity_id' => (int)$unit['id'], 'meta' => ['name' => $name, 'status' => ['from' => $unit['status'], 'to' => $status]]]);
                flash($status !== 'active' && $unit['status'] === 'active' && post('confirm') === '1'
                    ? "$name is now " . strtolower(UNIT_STATUSES[$status]) . '. Its existing bookings are kept — move those guests to another unit.' : 'Unit saved.',
                    post('confirm') === '1' ? 'warn' : 'ok');
            } else {
                $uid = scoped_insert('units', ['room_type_id' => (int)$rt['id'], 'name' => $name, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
                log_activity('unit.created', ['property_id' => $pid, 'entity_type' => 'unit', 'entity_id' => $uid, 'meta' => ['name' => $name, 'room_type' => $rt['name']]]);
                flash("$name added.");
            }
            redirect($self . '#units');
        }
    } elseif (str_starts_with($do, 'photo_')) {
        handle_photo_post('room_type_photos', $pid, ['room_type_id' => (int)$rt['id']]);
        redirect($self . '#photos');
    } else {
        abort(400);
    }
}

$units = $rt ? scoped_rows('units', 'room_type_id = ?', [$rt['id']], 'name') : [];
$photos = $rt ? scoped_rows('room_type_photos', 'room_type_id = ?', [$rt['id']], 'sort_order, id') : [];
$chosen = $rt ? room_type_amenity_ids($pid, (int)$rt['id']) : [];
$defs = room_type_defs();
$cur = h($p['currency']);
foreach (['base_rate', 'extra_adult_rate', 'extra_child_rate', 'extra_bed_rate'] as $f) $defs[$f]['label'] .= " ($cur)";
$dis = $edit ? '' : ' disabled';

layout_start($rt ? $rt['name'] : 'New room type', ['zone' => 'dashboard', 'active' => '/dashboard/rooms']);
page_head($rt ? $rt['name'] : 'New room type', $rt ? ($rt['is_active'] ? active_unit_count($pid, (int)$rt['id']) . ' active units' : 'Archived — guests can\'t book it') : 'What guests book. You add the units (actual rooms) next.',
    '<a class="btn ghost" href="/dashboard/rooms">All rooms</a>');
if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
?>
<?php if ($pendingUnit): ?>
  <div class="card warn-card" role="alert">
    <h2>Check before you change <?= h($pendingUnit['unit']['name']) ?></h2>
    <p><?= h($pendingUnit['unit']['name']) ?> has <b><?= (int)$pendingUnit['count'] ?> upcoming booking<?= $pendingUnit['count'] === 1 ? '' : 's' ?></b>. Setting it to <?= h(strtolower(UNIT_STATUSES[$pendingUnit['status']])) ?> stops new bookings, but the existing ones stay on this unit — you'll need to move those guests.</p>
    <form method="post" action="<?= h($self) ?>" class="inline"><?= csrf_field() ?>
      <input type="hidden" name="do" value="unit_save"><input type="hidden" name="unit_id" value="<?= (int)$pendingUnit['unit']['id'] ?>">
      <input type="hidden" name="name" value="<?= h($pendingUnit['name']) ?>"><input type="hidden" name="status" value="<?= h($pendingUnit['status']) ?>"><input type="hidden" name="confirm" value="1">
      <button class="btn danger" type="submit">Yes, set to <?= h(strtolower(UNIT_STATUSES[$pendingUnit['status']])) ?></button>
      <a class="btn ghost" href="<?= h($self) ?>#units">Cancel</a>
    </form>
  </div>
<?php endif; ?>

<form method="post" action="<?= h($self) ?>" class="card form">
  <?= csrf_field() ?><input type="hidden" name="do" value="save">
  <h2>Details</h2>
  <fieldset<?= $dis ?>>
  <div class="grid-2">
    <?= fields($defs, ['name', 'slug'], $values, $errors) ?>
  </div>
  <?= fields($defs, ['description'], $values, $errors) ?>
  <div class="grid-3">
    <?= fields($defs, ['max_adults', 'max_children', 'max_occupancy'], $values, $errors) ?>
  </div>
  <div class="grid-2">
    <?= fields($defs, ['base_occupancy', 'includes_all_rooms'], $values, $errors) ?>
  </div>
  <div class="grid-2">
    <?= fields($defs, ['bed_config', 'size_sqm'], $values, $errors) ?>
  </div>
  <div class="grid-3">
    <?= fields($defs, ['base_rate', 'extra_adult_rate', 'extra_child_rate'], $values, $errors) ?>
  </div>
  <div class="grid-2">
    <?= fields($defs, ['extra_bed_max', 'extra_bed_rate'], $values, $errors) ?>
  </div>
  <?= fields($defs, ['video_url', 'seo_title', 'seo_description'], $values, $errors) ?>
  </fieldset>
  <?php if ($edit): ?><div class="form-actions"><button class="btn pri" type="submit"><?= $rt ? 'Save' : 'Add room type' ?></button></div><?php endif; ?>
</form>

<?php if ($rt): ?>
<section class="card" id="units">
  <h2>Units</h2>
  <p class="muted small">Each unit is one bookable room of this type, like "Room 12" or "Garden Room 1". Only active units can be booked.</p>
  <?php if ($unitError): ?><div class="flash err" role="alert"><?= h($unitError) ?></div><?php endif; ?>
  <?php if (!$units): ?><p class="muted">No units yet — guests can't book this room type until it has at least one active unit.</p><?php endif; ?>
  <ul class="unit-list">
    <?php foreach ($units as $u): ?>
      <li>
        <?php if ($edit): ?>
          <form method="post" action="<?= h($self) ?>" class="unit-row"><?= csrf_field() ?><input type="hidden" name="do" value="unit_save"><input type="hidden" name="unit_id" value="<?= (int)$u['id'] ?>">
            <label class="sr-only" for="un<?= (int)$u['id'] ?>">Unit name</label><input type="text" id="un<?= (int)$u['id'] ?>" name="name" value="<?= h($u['name']) ?>" maxlength="100" required>
            <label class="sr-only" for="us<?= (int)$u['id'] ?>">Status</label>
            <select id="us<?= (int)$u['id'] ?>" name="status"><?php foreach (UNIT_STATUSES as $k => $l): ?><option value="<?= h($k) ?>"<?= $u['status'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
            <button class="btn sm" type="submit">Save</button>
          </form>
        <?php else: ?>
          <span class="grow"><?= h($u['name']) ?></span> <?= badge(UNIT_STATUSES[$u['status']], $u['status'] === 'active' ? 'ok' : ($u['status'] === 'maintenance' ? 'warn' : '')) ?>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php if ($edit): ?>
    <form method="post" action="<?= h($self) ?>" class="unit-row add"><?= csrf_field() ?><input type="hidden" name="do" value="unit_add">
      <label class="sr-only" for="new_unit">New unit name</label><input type="text" id="new_unit" name="name" maxlength="100" placeholder="e.g. <?= h($rt['name']) ?> <?= count($units) + 1 ?>" required>
      <input type="hidden" name="status" value="active">
      <button class="btn pri sm" type="submit">Add unit</button>
    </form>
  <?php endif; ?>
</section>

<section class="card" id="amenities">
  <h2>Amenities</h2>
  <form method="post" action="<?= h($self) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="amenities">
    <fieldset<?= $dis ?>>
    <?php foreach (amenities_grouped() as $cat => $list): ?>
      <h3 class="small-head"><?= h(AMENITY_CATEGORIES[$cat]) ?></h3>
      <div class="check-grid">
        <?php foreach ($list as $a): ?>
          <label class="check-pill"><input type="checkbox" name="amenities[]" value="<?= (int)$a['id'] ?>"<?= in_array((int)$a['id'], $chosen, true) ? ' checked' : '' ?>> <span><?= h($a['name']) ?></span></label>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
    </fieldset>
    <?php if ($edit): ?><div class="form-actions"><button class="btn pri" type="submit">Save amenities</button></div><?php endif; ?>
  </form>
</section>

<section class="card" id="photos">
  <h2>Photos</h2>
  <?php if ($edit): photo_manager('room_type_photos', $pid, $photos, $self, 'Show guests this room.');
  else: ?>
    <ul class="photo-grid"><?php foreach ($photos as $ph): ?><li class="photo"><img src="<?= h(photo_url($pid, $ph['thumb_path'] ?: $ph['path'])) ?>" alt="<?= h($ph['alt'] ?? '') ?>" loading="lazy"></li><?php endforeach; ?></ul>
    <?php if (!$photos): ?><p class="muted">No photos yet.</p><?php endif; ?>
  <?php endif; ?>
</section>

<?php if ($edit): ?>
<section class="card">
  <?php if ($rt['is_active']): ?>
    <h2>Archive</h2>
    <p class="muted small">Archived room types disappear from the booking page and the calendar. Past bookings keep their details. You can restore it any time.</p>
    <form method="post" action="<?= h($self) ?>" data-confirm="Archive <?= h($rt['name']) ?>? Guests won't be able to book it."><?= csrf_field() ?><input type="hidden" name="do" value="archive"><button class="btn danger" type="submit">Archive room type</button></form>
  <?php else: ?>
    <h2>Restore</h2>
    <form method="post" action="<?= h($self) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="restore"><button class="btn pri" type="submit">Restore room type</button></form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php endif; ?>
<?php layout_end();
