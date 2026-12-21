<?php
declare(strict_types=1);

// Housekeeping and maintenance: room cleaning state, tasks and issues. No guest names, contacts or prices on this page.
$pid = tenant_id();
$p = current_property();
$me = (int)current_user()['id'];
$manage = can('housekeeping.manage');
$today = property_today($p);
$staff = housekeeping_staff($pid);
$staffIds = array_map(fn($s) => (int)$s['id'], $staff);
if (is_post()) {
    $do = post('do');
    if ($do === 'cleaning') {
        $u = scoped_find('units', (int)post('unit'));
        if ($u && isset(CLEANING_STATUSES[post('status')])) {
            scoped_update('units', (int)$u['id'], ['cleaning_status' => post('status'), 'cleaning_updated_at' => now()]);
            if (post('status') === 'clean') q("UPDATE housekeeping_tasks SET status = 'done', done_at = ?, done_by = ? WHERE property_id = ? AND unit_id = ? AND status = 'open' AND kind IN ('turnover', 'clean') AND due_date <= ?", [now(), $me, $pid, $u['id'], $today]);
            log_activity('housekeeping.status', ['property_id' => $pid, 'entity_type' => 'unit', 'entity_id' => (int)$u['id'], 'meta' => ['unit' => $u['name'], 'status' => post('status')]]);
        }
    } elseif ($do === 'done') {
        $t = scoped_find('housekeeping_tasks', (int)post('task'));
        if ($t && $t['status'] === 'open' && ($manage || (int)$t['assigned_to'] === $me || !$t['assigned_to'])) scoped_update('housekeeping_tasks', (int)$t['id'], ['status' => 'done', 'done_at' => now(), 'done_by' => $me]);
    } elseif ($do === 'task' && $manage) {
        $u = scoped_find('units', (int)post('unit'));
        $who = (int)post('assigned_to');
        if (!$u || !isset(HK_TASK_KINDS[post('kind')]) || !valid_date(post('due_date')) || ($who && !in_array($who, $staffIds, true))) flash('Choose a room, a kind of task, a date and someone from your team.', 'err');
        else {
            scoped_insert('housekeeping_tasks', ['unit_id' => $u['id'], 'kind' => post('kind'), 'due_date' => post('due_date'), 'assigned_to' => $who ?: null,
                'note' => mb_substr(post('note'), 0, 500) ?: null, 'status' => 'open', 'created_by' => $me, 'created_at' => now()]);
            flash('Task added.');
        }
    } elseif ($do === 'assign' && $manage) {
        $t = scoped_find('housekeeping_tasks', (int)post('task'));
        $who = (int)post('assigned_to');
        if ($t && (!$who || in_array($who, $staffIds, true))) scoped_update('housekeeping_tasks', (int)$t['id'], ['assigned_to' => $who ?: null]);
    } elseif ($do === 'issue') {
        [$id, $err] = report_issue($pid, $_POST, $me, $manage);
        flash($err ?? 'Problem reported.', $err ? 'err' : 'ok');
    } elseif ($do === 'issue_status' && $manage) {
        $i = scoped_find('maintenance_issues', (int)post('issue'));
        if ($i && isset(ISSUE_STATUSES[post('status')])) {
            scoped_update('maintenance_issues', (int)$i['id'], ['status' => post('status'), 'resolved_at' => post('status') === 'resolved' ? now() : null, 'updated_at' => now()]);
            log_activity('maintenance.' . post('status'), ['property_id' => $pid, 'entity_type' => 'maintenance_issue', 'entity_id' => (int)$i['id'], 'meta' => ['title' => $i['title']]]);
            if (post('status') === 'resolved' && $i['block_to'] && $i['block_to'] >= $today) flash('Marked as fixed. The room is still blocked in the calendar until ' . nice_date($i['block_to']) . ': unblock it there if it can be booked sooner.', 'info');
        }
    }
    redirect('/dashboard/housekeeping' . (query('mine') ? '?mine=1' : ''));
}
$mine = current_role() === 'housekeeping' || query('mine') === '1';
$board = housekeeping_board($p);
$units = array_column($board, 'name', 'id');
$tasks = rows("SELECT t.*, u.name AS unit_name, s.name AS staff_name FROM housekeeping_tasks t JOIN units u ON u.id = t.unit_id AND u.property_id = t.property_id LEFT JOIN users s ON s.id = t.assigned_to
    WHERE t.property_id = ? AND t.status = 'open' AND t.due_date <= ?" . ($mine ? ' AND (t.assigned_to = ? OR t.assigned_to IS NULL)' : '') . ' ORDER BY t.due_date, u.name LIMIT 200',
    $mine ? [$pid, add_days($today, 7), $me] : [$pid, add_days($today, 7)]);
$issues = rows("SELECT i.*, u.name AS unit_name FROM maintenance_issues i LEFT JOIN units u ON u.id = i.unit_id AND u.property_id = i.property_id
    WHERE i.property_id = ? AND i.status <> 'resolved' ORDER BY FIELD(i.priority, 'urgent', 'normal', 'low'), i.id DESC LIMIT 100", [$pid]);
$form = fn(string $do, array $hidden, string $inner) => '<form method="post" action="/dashboard/housekeeping" class="inline">' . csrf_field() . '<input type="hidden" name="do" value="' . h($do) . '">'
    . implode('', array_map(fn($k, $v) => '<input type="hidden" name="' . h($k) . '" value="' . h((string)$v) . '">', array_keys($hidden), $hidden)) . $inner . '</form>';
$staffSelect = function (?int $sel, string $name = 'assigned_to') use ($staff) {
    $o = '<select name="' . h($name) . '" aria-label="Assign to"><option value="">Anyone</option>';
    foreach ($staff as $s) $o .= '<option value="' . (int)$s['id'] . '"' . ((int)$sel === (int)$s['id'] ? ' selected' : '') . '>' . h($s['name']) . '</option>';
    return $o . '</select>';
};
layout_start('Housekeeping', ['zone' => 'dashboard']);
page_head('Housekeeping', nice_date($today) . ' · rooms, cleaning and repairs', current_role() !== 'housekeeping' ? '<a class="btn ghost" href="/dashboard/housekeeping' . ($mine ? '' : '?mine=1') . '">' . ($mine ? 'All tasks' : 'My tasks') . '</a>' : '');
?>
<section class="card"><h2>Rooms today</h2>
<div class="table-wrap"><table class="table"><thead><tr><th>Room</th><th>Today</th><th>Cleaning</th><th></th></tr></thead><tbody>
<?php foreach ($board as $u): $f = $u['flags']; ?><tr>
  <td><b><?= h($u['name']) ?></b><br><span class="muted small"><?= h($u['type_name']) ?></span><?= $u['status'] === 'maintenance' ? ' ' . badge('Out of use', 'warn') : '' ?></td>
  <td class="small"><?= isset($f['leaves']) ? badge($f['leaves'] === 'left' ? 'Guests left' : 'Guests leave today', 'warn') . ' ' : '' ?><?= isset($f['arrives']) ? badge('Arrival · ' . (int)$f['arrives'] . ' guests', 'ok') . ' ' : '' ?><?= !empty($f['stays']) ? badge('Occupied') : '' ?><?= !$f ? '<span class="muted">Free</span>' : '' ?></td>
  <td><?= badge(CLEANING_STATUSES[$u['cleaning_status']], $u['cleaning_status'] === 'clean' ? 'ok' : 'warn') ?></td>
  <td class="nowrap"><?php foreach (CLEANING_STATUSES as $k => $l) if ($k !== $u['cleaning_status']) echo $form('cleaning', ['unit' => $u['id'], 'status' => $k], '<button class="btn sm ghost" type="submit">' . h($l) . '</button>'); ?></td>
</tr><?php endforeach; ?>
</tbody></table></div></section>

<section class="card"><h2>Tasks</h2>
<?php if (!$tasks): ?><p class="muted">Nothing to do in the next 7 days.</p><?php else: ?><ul class="feed">
<?php foreach ($tasks as $t): ?><li><b><?= h($t['unit_name']) ?></b> · <?= h(HK_TASK_KINDS[$t['kind']]) ?> · <?= $t['due_date'] < $today ? badge('Late', 'err') : ($t['due_date'] === $today ? badge('Today', 'warn') : h(nice_date($t['due_date']))) ?>
  <?= $t['note'] ? '<br><span class="small">' . h($t['note']) . '</span>' : '' ?><br>
  <span class="muted small"><?= h($t['staff_name'] ?? 'Not assigned') ?></span>
  <?= $form('done', ['task' => $t['id']], '<button class="btn sm pri" type="submit">Done</button>') ?>
  <?php if ($manage) echo $form('assign', ['task' => $t['id']], $staffSelect($t['assigned_to'] ? (int)$t['assigned_to'] : null) . '<button class="btn sm ghost" type="submit">Assign</button>'); ?></li>
<?php endforeach; ?></ul><?php endif; ?>
<?php if ($manage): ?>
<details class="policy"><summary>Add a task</summary>
  <form method="post" action="/dashboard/housekeeping" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="task">
    <div class="grid-2"><?= field('unit', ['label' => 'Room', 'type' => 'select', 'options' => $units, 'required' => true], '') ?>
    <?= field('kind', ['label' => 'Task', 'type' => 'select', 'options' => HK_TASK_KINDS, 'required' => true], 'clean') ?>
    <?= field('due_date', ['label' => 'Date', 'type' => 'date', 'required' => true], $today) ?>
    <div class="field"><label for="hk_who">Assign to</label><?= str_replace('<select ', '<select id="hk_who" ', $staffSelect(null)) ?></div></div>
    <?= field('note', ['label' => 'Note', 'maxlen' => 500], '') ?><button class="btn pri" type="submit">Add task</button></form></details>
<?php endif; ?>
</section>

<section class="card"><h2>Repairs</h2>
<?php if (!$issues): ?><p class="muted">No open problems.</p><?php else: ?><ul class="feed">
<?php foreach ($issues as $i): ?><li><?= badge(ISSUE_PRIORITIES[$i['priority']], $i['priority'] === 'urgent' ? 'err' : '') ?> <b><?= h($i['title']) ?></b><?= $i['unit_name'] ? ' · ' . h($i['unit_name']) : '' ?> · <?= h(ISSUE_STATUSES[$i['status']]) ?>
  <?= $i['details'] ? '<br><span class="small">' . nl2br(h($i['details'])) . '</span>' : '' ?>
  <?= $i['block_from'] ? '<br><span class="muted small">Out of use ' . h(nice_date($i['block_from'])) . ' – ' . h(nice_date($i['block_to'])) . '</span>' : '' ?>
  <?php if ($manage) foreach (ISSUE_STATUSES as $k => $l) if ($k !== $i['status']) echo ' ' . $form('issue_status', ['issue' => $i['id'], 'status' => $k], '<button class="btn sm ghost" type="submit">' . h($l) . '</button>'); ?></li>
<?php endforeach; ?></ul><?php endif; ?>
<details class="policy"><summary>Report a problem</summary>
  <form method="post" action="/dashboard/housekeeping" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="issue">
    <div class="grid-2"><?= field('title', ['label' => 'What is wrong?', 'required' => true, 'maxlen' => 150, 'placeholder' => 'Air conditioner leaking'], '') ?>
    <?= field('unit_id', ['label' => 'Room', 'type' => 'select', 'options' => ['' => 'Not a room'] + $units], '') ?>
    <?= field('priority', ['label' => 'Priority', 'type' => 'select', 'options' => ISSUE_PRIORITIES], 'normal') ?></div>
    <?= field('details', ['label' => 'Details', 'type' => 'textarea', 'rows' => 3, 'maxlen' => 2000], '') ?>
    <?php if ($manage): ?><p class="small muted">Take the room out of use while it is fixed (optional). Booked nights are never blocked: if any night is booked, nothing is saved and you are told which.</p>
    <div class="grid-2"><?= field('block_from', ['label' => 'First night out of use', 'type' => 'date'], '') ?><?= field('block_to', ['label' => 'Last night out of use', 'type' => 'date'], '') ?></div><?php endif; ?>
    <button class="btn pri" type="submit">Report</button></form></details>
</section>
<?php layout_end();
