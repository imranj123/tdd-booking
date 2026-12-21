<?php
declare(strict_types=1);

// Calendar: one availability_blocks row per unit per night (UNIQUE unit_id + date).
// Owners can add/remove owner_block and maintenance rows. booked and live booking_hold rows are never touched here.

const BLOCK_REASONS = ['owner_block' => 'Owner block', 'maintenance' => 'Maintenance'];
const MAX_BLOCK_NIGHTS = 366;

// Night state for each unit in [$from, $to): [unit_id][date] => ['state', 'note', 'booking_id'].
// Expired holds count as available.
function calendar_cells(int $propertyId, string $from, string $to): array
{
    $out = [];
    foreach (rows('SELECT unit_id, date, reason, note, booking_id, hold_expires_at FROM availability_blocks WHERE property_id = ? AND date >= ? AND date < ?', [$propertyId, $from, $to]) as $r) {
        if ($r['reason'] === 'booking_hold' && $r['hold_expires_at'] !== null && $r['hold_expires_at'] <= now()) continue;
        $out[(int)$r['unit_id']][$r['date']] = ['state' => $r['reason'], 'note' => $r['note'], 'booking_id' => $r['booking_id'] ? (int)$r['booking_id'] : null];
    }
    return $out;
}

// Checks the request and returns [unitIds, nights, error]. Units must belong to the property.
function block_request(int $propertyId, array $unitIds, string $from, string $to): array
{
    $unitIds = array_values(array_unique(array_filter(array_map('intval', $unitIds))));
    if (!$unitIds) return [[], [], 'Choose at least one room.'];
    if (!valid_date($from) || !valid_date($to)) return [[], [], 'Choose the first and last night.'];
    if ($to < $from) return [[], [], 'The last night must be on or after the first night.'];
    $nights = date_range($from, add_days($to, 1));
    if (count($nights) > MAX_BLOCK_NIGHTS) return [[], [], 'Block up to ' . MAX_BLOCK_NIGHTS . ' nights at a time.'];
    $in = implode(',', array_fill(0, count($unitIds), '?'));
    $found = (int)val("SELECT COUNT(*) FROM units WHERE property_id = ? AND id IN ($in)", [$propertyId, ...$unitIds]);
    if ($found !== count($unitIds)) return [[], [], 'One of those rooms doesn\'t exist.'];
    return [$unitIds, $nights, null];
}

// Nights in the range that are booked or held (live). Returns a readable list like "Garden Room 1: 20 Dec, 21 Dec".
function booked_conflicts(int $propertyId, array $unitIds, string $from, string $toInclusive): array
{
    $in = implode(',', array_fill(0, count($unitIds), '?'));
    $rows = rows("SELECT ab.date, u.name FROM availability_blocks ab JOIN units u ON u.id = ab.unit_id AND u.property_id = ab.property_id
                  WHERE ab.property_id = ? AND ab.unit_id IN ($in) AND ab.date BETWEEN ? AND ?
                  AND (ab.reason = 'booked' OR (ab.reason = 'booking_hold' AND (ab.hold_expires_at IS NULL OR ab.hold_expires_at > ?)))
                  ORDER BY u.name, ab.date", [$propertyId, ...$unitIds, $from, $toInclusive, now()]);
    $by = [];
    foreach ($rows as $r) $by[$r['name']][] = date('j M', strtotime($r['date']));
    $out = [];
    foreach ($by as $name => $dates) $out[] = $name . ': ' . implode(', ', array_slice($dates, 0, 6)) . (count($dates) > 6 ? ' +' . (count($dates) - 6) . ' more' : '');
    return $out;
}

/**
 * Blocks nights $from … $to (both inclusive) on the units. All or nothing.
 * Returns ['ok' => bool, 'error' => ?string, 'count' => nights blocked].
 */
function block_dates(int $propertyId, array $unitIds, string $from, string $to, string $reason, ?string $note, ?int $userId = null): array
{
    if (!isset(BLOCK_REASONS[$reason])) return ['ok' => false, 'error' => 'Choose a reason.', 'count' => 0];
    [$unitIds, $nights, $err] = block_request($propertyId, $unitIds, $from, $to);
    if ($err) return ['ok' => false, 'error' => $err, 'count' => 0];
    $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Lock the existing rows for these units and nights so a booking can't slip in between check and write.
        $in = implode(',', array_fill(0, count($unitIds), '?'));
        q("SELECT id FROM availability_blocks WHERE property_id = ? AND unit_id IN ($in) AND date BETWEEN ? AND ? FOR UPDATE", [$propertyId, ...$unitIds, $from, $to]);
        if ($c = booked_conflicts($propertyId, $unitIds, $from, $to)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Nothing was blocked. These nights are booked or on hold: ' . implode('; ', $c) . '.', 'count' => 0];
        }
        // Expired holds are free: clear them first.
        q("DELETE FROM availability_blocks WHERE property_id = ? AND unit_id IN ($in) AND date BETWEEN ? AND ? AND reason = 'booking_hold'", [$propertyId, ...$unitIds, $from, $to]);
        $n = 0;
        $ins = $pdo->prepare('INSERT INTO availability_blocks (property_id, unit_id, date, reason, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)
                              ON DUPLICATE KEY UPDATE reason = VALUES(reason), note = VALUES(note), created_by = VALUES(created_by)');
        foreach ($unitIds as $u) foreach ($nights as $d) { $ins->execute([$propertyId, $u, $d, $reason, $note, $userId, now()]); $n++; }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    log_activity('calendar.blocked', ['property_id' => $propertyId, 'meta' => ['units' => $unitIds, 'from' => $from, 'to' => $to, 'reason' => $reason, 'note' => $note]]);
    stats_rebuild($propertyId, $from, add_days($to, 1));
    channel_note_change($propertyId, 'availability', $from, add_days($to, 1));
    return ['ok' => true, 'error' => null, 'count' => $n];
}

// Removes owner blocks and maintenance on nights $from … $to. Refuses if any of them are booked or held.
function unblock_dates(int $propertyId, array $unitIds, string $from, string $to): array
{
    [$unitIds, , $err] = block_request($propertyId, $unitIds, $from, $to);
    if ($err) return ['ok' => false, 'error' => $err, 'count' => 0];
    if ($c = booked_conflicts($propertyId, $unitIds, $from, $to)) {
        return ['ok' => false, 'error' => 'Nothing was unblocked. These nights are booked or on hold, so they can only be freed by cancelling the booking: ' . implode('; ', $c) . '.', 'count' => 0];
    }
    $in = implode(',', array_fill(0, count($unitIds), '?'));
    $n = q("DELETE FROM availability_blocks WHERE property_id = ? AND unit_id IN ($in) AND date BETWEEN ? AND ? AND reason IN ('owner_block', 'maintenance')",
        [$propertyId, ...$unitIds, $from, $to])->rowCount();
    log_activity('calendar.unblocked', ['property_id' => $propertyId, 'meta' => ['units' => $unitIds, 'from' => $from, 'to' => $to, 'nights' => $n]]);
    stats_rebuild($propertyId, $from, add_days($to, 1));
    channel_note_change($propertyId, 'availability', $from, add_days($to, 1));
    return ['ok' => true, 'error' => null, 'count' => $n];
}
