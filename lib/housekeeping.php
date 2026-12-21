<?php
declare(strict_types=1);

// Phase 5: housekeeping and maintenance (feature `housekeeping`). The `housekeeping` role sees only this screen:
// rooms, their cleaning state, tasks and issues. Never guest names, contacts or money.

const CLEANING_STATUSES = ['clean' => 'Clean', 'dirty' => 'Needs cleaning', 'inspect' => 'Ready to check'];
const HK_TASK_KINDS = ['turnover' => 'Clean after check-out', 'clean' => 'Clean', 'inspect' => 'Check the room', 'other' => 'Other'];
const ISSUE_PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'urgent' => 'Urgent'];
const ISSUE_STATUSES = ['open' => 'Open', 'in_progress' => 'Being fixed', 'resolved' => 'Fixed'];

// Pages the housekeeping role may open. Everything else in the dashboard is refused by the router.
const HOUSEKEEPING_ROLE_PAGES = ['dashboard/housekeeping'];

/** After check-out: the rooms need cleaning and get a task for today. Safe to repeat. */
function housekeeping_after_checkout(array $b): void
{
    $pid = (int)$b['property_id'];
    if (!feature_on('housekeeping', $pid)) return;
    $today = property_today(booking_property($b));
    foreach (rows('SELECT DISTINCT unit_id FROM booking_rooms WHERE property_id = ? AND booking_id = ? AND unit_id IS NOT NULL', [$pid, $b['id']]) as $r) {
        q("UPDATE units SET cleaning_status = 'dirty', cleaning_updated_at = ? WHERE id = ? AND property_id = ?", [now(), $r['unit_id'], $pid]);
        q("INSERT IGNORE INTO housekeeping_tasks (property_id, unit_id, booking_id, kind, due_date, status, created_at) VALUES (?, ?, ?, 'turnover', ?, 'open', ?)", [$pid, $r['unit_id'], $b['id'], $today, now()]);
    }
}

/** Nightly: a cleaning task for every room whose guests leave today, so the list is ready in the morning. Returns tasks added. */
function plan_housekeeping_day(): int
{
    $n = 0;
    foreach (rows("SELECT * FROM properties WHERE status = 'active' AND is_demo = 0") as $p) {
        if (!feature_on('housekeeping', (int)$p['id'])) continue;
        $today = property_today($p);
        $n += q("INSERT IGNORE INTO housekeeping_tasks (property_id, unit_id, booking_id, kind, due_date, status, created_at)
            SELECT DISTINCT br.property_id, br.unit_id, b.id, 'turnover', ?, 'open', ? FROM bookings b JOIN booking_rooms br ON br.booking_id = b.id AND br.property_id = b.property_id
            WHERE b.property_id = ? AND b.check_out = ? AND b.status IN ('confirmed', 'checked_in') AND br.unit_id IS NOT NULL", [$today, now(), $p['id'], $today])->rowCount();
    }
    return $n;
}

/** Today's picture per unit, without guest details: who leaves, who arrives, who stays. */
function housekeeping_board(array $p): array
{
    $pid = (int)$p['id'];
    $today = property_today($p);
    $units = rows("SELECT u.id, u.name, u.status, u.cleaning_status, u.cleaning_updated_at, rt.name AS type_name FROM units u JOIN room_types rt ON rt.id = u.room_type_id AND rt.property_id = u.property_id
        WHERE u.property_id = ? AND u.status <> 'inactive' ORDER BY rt.sort_order, CHAR_LENGTH(u.name), u.name", [$pid]);
    $flags = [];
    foreach (rows("SELECT br.unit_id, b.check_in, b.check_out, b.status, b.adults, b.children FROM bookings b JOIN booking_rooms br ON br.booking_id = b.id AND br.property_id = b.property_id
        WHERE b.property_id = ? AND b.status IN ('confirmed', 'checked_in', 'checked_out') AND b.check_in <= ? AND b.check_out >= ?", [$pid, $today, $today]) as $r) {
        $u = (int)$r['unit_id'];
        if ($r['check_out'] === $today) $flags[$u]['leaves'] = $r['status'] === 'checked_out' ? 'left' : 'today';
        if ($r['check_in'] === $today) $flags[$u]['arrives'] = (int)$r['adults'] + (int)$r['children'];
        if ($r['check_in'] < $today && $r['check_out'] > $today) $flags[$u]['stays'] = true;
    }
    foreach ($units as &$u) $u['flags'] = $flags[(int)$u['id']] ?? [];
    return $units;
}

function housekeeping_staff(int $pid): array
{
    return rows('SELECT u.id, u.name, pu.role FROM property_users pu JOIN users u ON u.id = pu.user_id WHERE pu.property_id = ? ORDER BY u.name', [$pid]);
}

/** Reports a problem. An issue may block nights for repair, but never nights that are booked: those are refused and shown. Returns [id or null, error]. */
function report_issue(int $pid, array $in, int $userId, bool $manage): array
{
    $title = trim((string)($in['title'] ?? ''));
    if (mb_strlen($title) < 3 || mb_strlen($title) > 150) return [null, 'Describe the problem in a few words.'];
    $unit = (int)($in['unit_id'] ?? 0) ?: null;
    if ($unit && !val('SELECT id FROM units WHERE id = ? AND property_id = ?', [$unit, $pid])) return [null, 'Choose a room from this property.'];
    $prio = isset(ISSUE_PRIORITIES[$in['priority'] ?? '']) ? $in['priority'] : 'normal';
    $from = trim((string)($in['block_from'] ?? ''));
    $to = trim((string)($in['block_to'] ?? ''));
    if ($manage && $from !== '') {
        if (!$unit) return [null, 'Choose the room to take out of use.'];
        $res = block_dates($pid, [$unit], $from, $to ?: $from, 'maintenance', $title, $userId);
        if (!$res['ok']) return [null, 'The room was not taken out of use: ' . $res['error'] . ' The issue was not saved.'];
    } else $from = $to = '';
    $id = insert('maintenance_issues', ['property_id' => $pid, 'unit_id' => $unit, 'title' => $title, 'details' => mb_substr(trim((string)($in['details'] ?? '')), 0, 2000) ?: null,
        'priority' => $prio, 'status' => 'open', 'reported_by' => $userId, 'block_from' => $from ?: null, 'block_to' => $from ? ($to ?: $from) : null,
        'created_at' => now(), 'updated_at' => now()]);
    log_activity('maintenance.reported', ['property_id' => $pid, 'entity_type' => 'maintenance_issue', 'entity_id' => $id, 'meta' => ['title' => $title, 'priority' => $prio]]);
    return [$id, null];
}
