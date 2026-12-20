<?php
declare(strict_types=1);

// Promo codes and automatic deals: list with uses and revenue, and an add/edit form.
$pid = tenant_id();
$p = current_property();
$cur = $p['currency'];
$edit = can('inventory.edit');
$types = scoped_rows('room_types', '1 = 1', [], 'sort_order, id');
$mode = $params['id'] ?? null;

if ($mode === null) {
    $promos = rows("SELECT pr.*,
          (SELECT COUNT(*) FROM promotion_uses u WHERE u.property_id = pr.property_id AND u.promotion_id = pr.id AND u.status = 'used') AS uses,
          (SELECT COALESCE(SUM(u.discount), 0) FROM promotion_uses u WHERE u.property_id = pr.property_id AND u.promotion_id = pr.id AND u.status = 'used') AS discount_given,
          (SELECT COALESCE(SUM(b.total), 0) FROM bookings b WHERE b.property_id = pr.property_id AND b.promotion_id = pr.id AND b.status IN ('confirmed','checked_in','checked_out')) AS revenue
        FROM promotions pr WHERE pr.property_id = ? ORDER BY pr.is_active DESC, pr.kind, pr.name", [$pid]);
    layout_start('Promotions', ['zone' => 'dashboard', 'active' => '/dashboard/promotions']);
    page_head('Promotions', 'Promo codes guests type in, and deals that apply on their own. ' . ($p['allow_deal_stacking'] ? 'A code can combine with one automatic deal.' : 'Guests get the single best discount (change this under Stay & policies).'),
        $edit ? '<a class="btn pri" href="/dashboard/promotions/new">Add promotion</a>' : '');
    ?>
    <section class="card">
    <?php if (!$promos): ?><p class="muted">No promotions yet.</p><?php else: ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Name</th><th>Type</th><th>Discount</th><th class="num">Bookings</th><th class="num">Discount given</th><th class="num">Booking revenue</th><th></th></tr></thead>
      <tbody><?php foreach ($promos as $r): ?>
        <tr><td><?= h($r['name']) ?><?= $r['code'] ? ' <code>' . h($r['code']) . '</code>' : '' ?><?= $r['is_active'] ? '' : ' ' . badge('Off') ?></td>
          <td><?= h(PROMO_KINDS[$r['kind']]) ?></td>
          <td class="nowrap"><?= h($r['discount_type'] === 'percent' ? rtrim(rtrim((string)$r['value'], '0'), '.') . '%' : ($r['discount_type'] === 'fixed' ? money($r['value'], $cur) : "Stay {$r['stay_nights']}, pay {$r['pay_nights']}")) ?></td>
          <td class="num"><?= (int)$r['uses'] ?><?= $r['max_uses'] ? ' / ' . (int)$r['max_uses'] : '' ?></td>
          <td class="num"><?= h(money($r['discount_given'], $cur)) ?></td><td class="num"><?= h(money($r['revenue'], $cur)) ?></td>
          <td><?= $edit ? '<a href="/dashboard/promotions/' . (int)$r['id'] . '">Edit</a>' : '' ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
    </section>
    <?php layout_end();
    return;
}

$id = $mode === 'new' ? null : (int)$mode;
$pr = $id ? scoped_find('promotions', $id) : null;
if ($id && !$pr) abort(404);
$self = $pr ? '/dashboard/promotions/' . $pr['id'] : '/dashboard/promotions/new';
$defs = promo_defs($types);
foreach (['min_value'] as $f) $defs[$f]['label'] .= " ($cur)";
$names = array_keys($defs);
$values = $pr ?? ['kind' => 'code', 'discount_type' => 'percent', 'is_active' => 1];
$chosenRt = $pr && $pr['room_type_ids'] ? array_map('intval', json_decode($pr['room_type_ids'], true) ?: []) : [];
$errors = [];
if (is_post()) {
    if (($_POST['do'] ?? '') === 'delete' && $pr) {
        if (scoped_count('promotion_uses', 'promotion_id = ?', [$pr['id']])) { scoped_update('promotions', (int)$pr['id'], ['is_active' => 0]); flash('This promotion has been used, so it was switched off instead of deleted.'); }
        else { scoped_delete('promotions', (int)$pr['id']); flash('Promotion deleted.'); }
        log_activity('promo.deleted', ['property_id' => $pid, 'entity_type' => 'promotion', 'entity_id' => (int)$pr['id'], 'meta' => ['name' => $pr['name']]]);
        redirect('/dashboard/promotions');
    }
    [$data, $errors] = validate_fields($defs, $names, $_POST);
    if (!$errors) [$data, $errors] = validate_promo($data, (array)($_POST['room_type_ids'] ?? []), $id, $pid);
    if (!$errors) {
        if ($pr) { scoped_update('promotions', (int)$pr['id'], $data); $pidRow = (int)$pr['id']; }
        else $pidRow = scoped_insert('promotions', $data + ['created_at' => now(), 'updated_at' => now()]);
        log_activity($pr ? 'promo.updated' : 'promo.created', ['property_id' => $pid, 'entity_type' => 'promotion', 'entity_id' => $pidRow, 'meta' => $pr ? ['name' => $data['name'], 'changes' => change_set($pr, $data)] : $data]);
        flash('Promotion saved.');
        redirect('/dashboard/promotions');
    }
    $values = array_merge($values, $_POST);
    $chosenRt = array_map('intval', (array)($_POST['room_type_ids'] ?? []));
}

layout_start($pr ? 'Edit promotion' : 'New promotion', ['zone' => 'dashboard', 'active' => '/dashboard/promotions']);
page_head($pr ? 'Edit promotion' : 'New promotion', 'Discounts apply to the room total, before add-ons, service charge and VAT.', '<a class="btn ghost" href="/dashboard/promotions">Back</a>');
if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
?>
<form method="post" action="<?= h($self) ?>" class="card form">
  <?= csrf_field() ?>
  <div class="grid-3"><?= fields($defs, ['kind', 'code', 'name'], $values, $errors) ?></div>
  <div class="grid-2"><?= fields($defs, ['discount_type', 'value'], $values, $errors) ?></div>
  <div class="grid-3"><?= fields($defs, ['stay_nights', 'pay_nights', 'threshold_days'], $values, $errors) ?></div>
  <div class="grid-2"><?= fields($defs, ['stay_from', 'stay_to', 'book_from', 'book_to'], $values, $errors) ?></div>
  <div class="grid-2"><?= fields($defs, ['min_nights', 'min_value', 'max_uses', 'max_uses_per_email'], $values, $errors) ?></div>
  <fieldset><legend>Room types (none ticked = all)</legend><div class="check-grid">
    <?php foreach ($types as $t): ?><label class="check-pill"><input type="checkbox" name="room_type_ids[]" value="<?= (int)$t['id'] ?>"<?= in_array((int)$t['id'], $chosenRt, true) ? ' checked' : '' ?>> <span><?= h($t['name']) ?></span></label><?php endforeach; ?>
  </div></fieldset>
  <?= fields($defs, ['is_active'], $values, $errors) ?>
  <div class="form-actions"><button class="btn pri" type="submit">Save promotion</button></div>
</form>
<?php if ($pr): ?>
<form method="post" action="<?= h($self) ?>" class="card" data-confirm="Delete this promotion?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><button class="btn ghost" type="submit">Delete promotion</button></form>
<?php endif;
layout_end();
