<?php
declare(strict_types=1);

// Add-ons (extras) guests can pick: list, add/edit form with a photo, and the schedule of booked add-ons.
$pid = tenant_id();
$p = current_property();
$cur = $p['currency'];
$edit = can('inventory.edit');
$types = scoped_rows('room_types', '1 = 1', [], 'sort_order, id');
$mode = $params['id'] ?? null;

if ($mode === 'schedule') {
    $from = valid_date((string)query('from')) ? (string)query('from') : property_today($p);
    $to = add_days($from, 13);
    $exp = feature_on('experiences', $pid);
    $sup = $exp ? array_column(rows('SELECT id, supplier_name, supplier_phone, supplier_email FROM addons WHERE property_id = ?', [$pid]), null, 'id') : [];
    $lines = rows("SELECT ba.*, b.reference, b.guest_name, b.check_in, b.check_out, b.adults, b.children, b.id AS bid FROM booking_addons ba
        JOIN bookings b ON b.id = ba.booking_id AND b.property_id = ba.property_id
        WHERE ba.property_id = ? AND b.status IN ('confirmed','checked_in','awaiting_approval') AND COALESCE(ba.service_date, b.check_in) BETWEEN ? AND ?
        ORDER BY COALESCE(ba.service_date, b.check_in), ba.name", [$pid, $from, $to]);
    layout_start('Add-on schedule', ['zone' => 'dashboard', 'active' => '/dashboard/addons']);
    page_head('Add-on schedule', 'Booked add-ons for the next two weeks, by day.', '<a class="btn ghost" href="/dashboard/addons">Add-ons</a>');
    ?>
    <form method="get" class="card form inline-form"><label>From <input type="date" name="from" value="<?= h($from) ?>"></label> <button class="btn ghost" type="submit">Show</button></form>
    <section class="card">
    <?php if (!$lines): ?><p class="muted">Nothing booked from <?= h(nice_date($from)) ?> to <?= h(nice_date($to)) ?>.</p><?php else: $day = null; ?>
    <div class="table-wrap"><table class="table"><thead><tr><th>Day</th><th>Add-on</th><th>Guest</th><th>Details</th><?= $exp ? '<th>Supplier</th>' : '' ?></tr></thead><tbody>
    <?php foreach ($lines as $l): $d = $l['service_date'] ?: $l['check_in']; $info = $l['info'] ? (json_decode($l['info'], true) ?: []) : []; ?>
      <tr><td class="nowrap"><?= $d !== $day ? h(date('D j M', strtotime($day = $d))) : '' ?></td>
        <td><?= h($l['name']) ?><?= (int)$l['quantity'] > 1 ? ' × ' . (int)$l['quantity'] : '' ?></td>
        <td><a href="/dashboard/bookings/<?= (int)$l['bid'] ?>"><?= h($l['reference']) ?></a> · <?= h($l['guest_name']) ?></td>
        <td class="small"><?php foreach ($info as $k => $v) if ((string)$v !== '') echo h($k) . ': ' . h((string)$v) . '<br>'; ?></td>
        <?php if ($exp): $s = $sup[(int)$l['addon_id']] ?? null; ?><td class="small"><?php if ($s && ($s['supplier_name'] || $s['supplier_phone'] || $s['supplier_email'])): ?><?= h((string)$s['supplier_name']) ?>
          <?php if ($s['supplier_phone']): ?><br><a href="tel:<?= h(preg_replace('/[^\d+]/', '', $s['supplier_phone'])) ?>"><?= h($s['supplier_phone']) ?></a><?php endif; ?>
          <?php if ($m = supplier_mailto($l, $s, $p)): ?><br><a href="<?= h($m) ?>">Email the details</a><?php endif; ?><?php else: ?><span class="muted">—</span><?php endif; ?></td><?php endif; ?></tr>
    <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
    </section>
    <?php layout_end();
    return;
}

if ($mode === null) {
    $list = rows("SELECT a.*, (SELECT COUNT(*) FROM booking_addons ba JOIN bookings b ON b.id = ba.booking_id AND b.property_id = ba.property_id
        WHERE ba.property_id = a.property_id AND ba.addon_id = a.id AND b.status IN ('confirmed','checked_in','checked_out')) AS sold
        FROM addons a WHERE a.property_id = ? ORDER BY a.is_active DESC, a.sort_order, a.id", [$pid]);
    layout_start('Add-ons', ['zone' => 'dashboard', 'active' => '/dashboard/addons']);
    page_head('Add-ons', 'Extras guests can add on the "Enhance your stay" step: transfers, meals, tours.',
        '<a class="btn ghost" href="/dashboard/addons/schedule">Schedule</a>' . ($edit ? ' <a class="btn pri" href="/dashboard/addons/new">Add add-on</a>' : ''));
    ?>
    <section class="card">
    <?php if (!$list): ?><p class="muted">No add-ons yet.</p><?php else: ?>
    <div class="table-wrap"><table class="table"><thead><tr><th>Add-on</th><th class="num">Price</th><th>Charged</th><th class="num">Sold</th><th></th></tr></thead><tbody>
    <?php foreach ($list as $a): ?>
      <tr><td><?= h($a['name']) ?><?= $a['is_active'] ? '' : ' ' . badge('Off') ?><?= $a['lead_hours'] ? ' <span class="muted small">' . (int)$a['lead_hours'] . 'h notice</span>' : '' ?></td>
        <td class="num"><?= h(money($a['price'], $cur)) ?></td><td><?= h(ADDON_PRICING[$a['pricing_type']]) ?></td><td class="num"><?= (int)$a['sold'] ?></td>
    <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
    </section>
    <?php if (feature_on('addon_upsell', $pid) && $list): $res = upsell_results($pid); ?>
    <section class="card"><h2>Results per add-on</h2>
      <p class="muted small">Live bookings only. "Asked after booking" counts requests from the guest's booking page; "Added" are the ones your team accepted.</p>
      <div class="table-wrap"><table class="table"><thead><tr><th>Add-on</th><th class="num">With the booking</th><th class="num">Asked after booking</th><th class="num">Added</th><th class="num">Income</th></tr></thead><tbody>
      <?php foreach ($res as $r): ?><tr><td><?= h($r['name']) ?><?= $r['offer_after_booking'] ? ' ' . badge('After booking', 'ok') : '' ?></td><td class="num"><?= (int)$r['with_booking'] ?></td><td class="num"><?= (int)$r['asked'] ?></td><td class="num"><?= (int)$r['added'] ?></td><td class="num"><?= h(money(from_cents($r['revenue']), $cur)) ?></td></tr><?php endforeach; ?>
      </tbody></table></div></section>
    <?php endif; ?>
    <?php layout_end();
    return;
}

if (!$edit) abort(403);
$id = $mode === 'new' ? null : (int)$mode;
$a = $id ? scoped_find('addons', $id) : null;
if ($id && !$a) abort(404);
$self = $a ? '/dashboard/addons/' . $a['id'] : '/dashboard/addons/new';
$defs = addon_defs($types);
$defs['price']['label'] .= " ($cur)";
$exp = feature_on('experiences', $pid);
if ($exp) $defs += experience_defs();
$names = array_keys($defs);
$values = $a ? $a + ['info_fields_text' => implode(', ', addon_info_fields($a))] : ['pricing_type' => 'per_booking', 'taxable' => 1, 'is_active' => 1, 'max_quantity' => 1, 'lead_hours' => 0];
$chosenRt = $a && $a['room_type_ids'] ? array_map('intval', json_decode($a['room_type_ids'], true) ?: []) : [];
$errors = [];
if (is_post()) {
    if (($_POST['do'] ?? '') === 'delete' && $a) {
        if (scoped_count('booking_addons', 'addon_id = ?', [$a['id']])) { scoped_update('addons', (int)$a['id'], ['is_active' => 0]); flash('This add-on is on bookings, so it was switched off instead of deleted.'); }
        else { scoped_delete('addons', (int)$a['id']); flash('Add-on deleted.'); }
        log_activity('addon.deleted', ['property_id' => $pid, 'entity_type' => 'addon', 'entity_id' => (int)$a['id'], 'meta' => ['name' => $a['name']]]);
        redirect('/dashboard/addons');
    }
    [$data, $errors] = validate_fields($defs, $names, $_POST);
    if (!$errors && $data['available_from'] && $data['available_to'] && $data['available_to'] < $data['available_from']) $errors['available_to'] = 'Must be after the start.';
    $file = $_FILES['photo'] ?? null;
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($err = photo_upload_error($file)) $errors['photo'] = $err;
    }
    if (!$errors) {
        $info = array_values(array_filter(array_map(fn($s) => mb_substr(trim($s), 0, 60), explode(',', (string)$data['info_fields_text'])), 'strlen'));
        unset($data['info_fields_text']);
        $data['info_fields'] = $info ? e_json(array_slice($info, 0, 6)) : null;
        if ($data['pricing_type'] !== 'per_item') $data['max_quantity'] = 1;
        $valid = array_map('intval', array_column($types, 'id'));
        $ids = array_values(array_intersect(array_map('intval', (array)($_POST['room_type_ids'] ?? [])), $valid));
        $data['room_type_ids'] = $ids ? e_json($ids) : null;
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $stored = store_uploaded_photo($pid, $file);
            $data['photo_path'] = $stored['path'];
        }
        if ($a) { scoped_update('addons', (int)$a['id'], $data); $rid = (int)$a['id']; }
        else $rid = scoped_insert('addons', $data + ['sort_order' => (int)val('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM addons WHERE property_id = ?', [$pid]), 'created_at' => now(), 'updated_at' => now()]);
        log_activity($a ? 'addon.updated' : 'addon.created', ['property_id' => $pid, 'entity_type' => 'addon', 'entity_id' => $rid, 'meta' => ['name' => $data['name'], 'price' => $data['price'], 'pricing_type' => $data['pricing_type']] + ($a ? ['changes' => change_set($a, array_diff_key($data, ['photo_path' => 1]))] : [])]);
        flash('Add-on saved.');
        redirect('/dashboard/addons');
    }
    $values = array_merge($values, $_POST);
    $chosenRt = array_map('intval', (array)($_POST['room_type_ids'] ?? []));
}

layout_start($a ? 'Edit add-on' : 'New add-on', ['zone' => 'dashboard', 'active' => '/dashboard/addons']);
page_head($a ? 'Edit add-on' : 'New add-on', 'Prices on existing bookings never change when you edit this.', '<a class="btn ghost" href="/dashboard/addons">Back</a>');
if ($errors) echo '<div class="flash err" role="alert">' . h($errors['photo'] ?? 'Please fix the highlighted fields.') . '</div>';
?>
<form method="post" action="<?= h($self) ?>" class="card form" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <?= fields($defs, ['name', 'description'], $values, $errors) ?>
  <?php if ($exp): ?><div class="grid-2"><?= fields($defs, ['category', 'supplier_name', 'supplier_phone', 'supplier_email'], $values + ['category' => 'extra'], $errors) ?></div>
  <p class="muted small">The guest pays you for it like any add-on; you pay your supplier yourself.</p><?php endif; ?>
  <div class="grid-3"><?= fields($defs, ['price', 'pricing_type', 'max_quantity'], $values, $errors) ?></div>
  <div class="grid-2"><?= fields($defs, ['info_fields_text', 'lead_hours', 'min_nights'], $values, $errors) ?></div>
  <div class="grid-2"><?= fields($defs, ['available_from', 'available_to'], $values, $errors) ?></div>
  <fieldset><legend>Room types (none ticked = all)</legend><div class="check-grid">
    <?php foreach ($types as $t): ?><label class="check-pill"><input type="checkbox" name="room_type_ids[]" value="<?= (int)$t['id'] ?>"<?= in_array((int)$t['id'], $chosenRt, true) ? ' checked' : '' ?>> <span><?= h($t['name']) ?></span></label><?php endforeach; ?>
  </div></fieldset>
  <div class="field"><label for="photo">Photo</label><?php if ($a && $a['photo_path']): ?><img src="<?= h(photo_url($pid, $a['photo_path'])) ?>" alt="" style="max-width:160px;border-radius:12px;display:block;margin-bottom:6px"><?php endif; ?><input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp"></div>
  <?= fields($defs, array_merge(['taxable', 'is_active'], feature_on('addon_upsell', $pid) ? ['offer_after_booking'] : []), $values, $errors) ?>
  <div class="form-actions"><button class="btn pri" type="submit">Save add-on</button></div>
</form>
<?php if ($a): ?>
<form method="post" action="<?= h($self) ?>" class="card" data-confirm="Delete this add-on?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><button class="btn ghost" type="submit">Delete add-on</button></form>
<?php endif;
layout_end();
