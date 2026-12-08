<?php
declare(strict_types=1);

// Room types, units and amenities. All functions take the property id and filter by it.

const UNIT_STATUSES = ['active' => 'Active', 'maintenance' => 'Maintenance', 'inactive' => 'Inactive'];
const AMENITY_CATEGORIES = ['room' => 'Room', 'bathroom' => 'Bathroom', 'view' => 'View', 'property' => 'Property'];
// Bookings in these states hold their rooms.
const LIVE_BOOKING_STATUSES = ['pending', 'confirmed', 'checked_in'];

function room_type_defs(): array
{
    return [
        'name' => ['label' => 'Name', 'required' => true, 'maxlen' => 120, 'placeholder' => 'Deluxe Double'],
        'slug' => ['label' => 'Slug', 'type' => 'slug', 'maxlen' => 80, 'help' => 'Used in links. Leave empty to make one from the name.'],
        'description' => ['label' => 'Description', 'type' => 'textarea', 'maxlen' => 5000, 'rows' => 4],
        'max_adults' => ['label' => 'Max adults', 'type' => 'int', 'required' => true, 'min' => 1, 'max' => 50, 'default' => 2],
        'max_children' => ['label' => 'Max children', 'type' => 'int', 'required' => true, 'min' => 0, 'max' => 50, 'default' => 0],
        'max_occupancy' => ['label' => 'Max guests in total', 'type' => 'int', 'required' => true, 'min' => 1, 'max' => 50, 'default' => 2],
        'base_occupancy' => ['label' => 'Guests included in the rate', 'type' => 'int', 'required' => true, 'min' => 1, 'max' => 50, 'default' => 2, 'help' => 'Extra adult/child charges apply above this.'],
        'includes_all_rooms' => ['label' => 'Whole property — booking this blocks every other room, and any other booking blocks this', 'type' => 'checkbox'],
        'bed_config' => ['label' => 'Beds', 'maxlen' => 150, 'placeholder' => '1 king bed'],
        'size_sqm' => ['label' => 'Size (m²)', 'type' => 'decimal', 'min' => 1, 'max' => 99999],
        'base_rate' => ['label' => 'Base rate per night', 'type' => 'decimal', 'required' => true, 'min' => 0.01, 'max' => 99999999, 'help' => 'Used on nights no season covers.'],
        'extra_adult_rate' => ['label' => 'Extra adult per night', 'type' => 'decimal', 'min' => 0, 'max' => 99999999],
        'extra_child_rate' => ['label' => 'Extra child per night', 'type' => 'decimal', 'min' => 0, 'max' => 99999999],
        'extra_bed_max' => ['label' => 'Extra beds allowed', 'type' => 'int', 'min' => 0, 'max' => 10, 'default' => 0],
        'extra_bed_rate' => ['label' => 'Extra bed per night', 'type' => 'decimal', 'min' => 0, 'max' => 99999999],
        'video_url' => ['label' => 'Video (YouTube or Vimeo link)', 'maxlen' => 255, 'placeholder' => 'https://youtu.be/…'],
        'seo_title' => ['label' => 'Page title for Google', 'maxlen' => 160, 'help' => 'Leave empty for "Room name · Property name".'],
        'seo_description' => ['label' => 'Description for Google', 'type' => 'textarea', 'rows' => 2, 'maxlen' => 300, 'help' => 'About 150 characters. Leave empty to use the room description.'],
    ];
}

function slugify(string $s): string
{
    $s = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-'));
    return substr($s, 0, 80) ?: 'room';
}

function validate_room_type(int $propertyId, array $in, ?int $id = null): array
{
    $names = array_keys(room_type_defs());
    if (($in['slug'] ?? '') === '' && ($in['name'] ?? '') !== '') $in['slug'] = slugify((string)$in['name']);
    [$data, $errors] = validate_fields(room_type_defs(), $names, $in);
    if (isset($errors['slug']) && str_contains($errors['slug'], 'reserved')) unset($errors['slug']); // reserved words are only for property slugs
    if (!isset($errors['max_occupancy'], $errors['max_adults']) && is_int($data['max_occupancy']) && is_int($data['max_adults']) && $data['max_occupancy'] < $data['max_adults']) {
        $errors['max_occupancy'] = 'Max guests must be at least the max adults.';
    }
    if (!isset($errors['base_occupancy']) && is_int($data['base_occupancy']) && is_int($data['max_occupancy']) && $data['base_occupancy'] > $data['max_occupancy']) {
        $errors['base_occupancy'] = 'Keep this at or below the max guests.';
    }
    if (!isset($errors['video_url']) && $data['video_url'] && !video_embed_url($data['video_url'])) $errors['video_url'] = 'Paste a YouTube or Vimeo link.';
    if (!isset($errors['slug']) && $data['slug'] && val('SELECT id FROM room_types WHERE property_id = ? AND slug = ? AND id <> ?', [$propertyId, $data['slug'], $id ?? 0])) {
        $errors['slug'] = 'Another room type already uses this slug.';
    }
    return [$data, $errors];
}

// Bookings that still hold this room type in the future (check-out after today).
function future_bookings_for_room_type(int $propertyId, int $roomTypeId, array $statuses = ['confirmed', 'checked_in']): int
{
    $in = implode(',', array_fill(0, count($statuses), '?'));
    return (int)val("SELECT COUNT(DISTINCT b.id) FROM bookings b JOIN booking_rooms br ON br.booking_id = b.id AND br.property_id = b.property_id
                     WHERE b.property_id = ? AND br.room_type_id = ? AND b.check_out > ? AND b.status IN ($in)",
        [$propertyId, $roomTypeId, date('Y-m-d'), ...$statuses]);
}

// Bookings (held or booked) on this unit from today on.
function future_bookings_for_unit(int $propertyId, int $unitId): int
{
    return (int)val("SELECT COUNT(DISTINCT booking_id) FROM availability_blocks WHERE property_id = ? AND unit_id = ? AND date >= ?
                     AND booking_id IS NOT NULL AND (reason = 'booked' OR (reason = 'booking_hold' AND hold_expires_at > ?))",
        [$propertyId, $unitId, date('Y-m-d'), now()]);
}

function active_unit_count(int $propertyId, ?int $roomTypeId = null): int
{
    return (int)val("SELECT COUNT(*) FROM units u JOIN room_types rt ON rt.id = u.room_type_id AND rt.property_id = u.property_id
                     WHERE u.property_id = ? AND u.status = 'active' AND rt.is_active = 1" . ($roomTypeId ? ' AND u.room_type_id = ?' : ''),
        $roomTypeId ? [$propertyId, $roomTypeId] : [$propertyId]);
}

function amenities_grouped(bool $activeOnly = true): array
{
    $out = [];
    foreach (rows('SELECT * FROM amenities' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY FIELD(category, \'room\', \'bathroom\', \'view\', \'property\'), sort_order, name') as $a) {
        $out[$a['category']][] = $a;
    }
    return $out;
}

function room_type_amenity_ids(int $propertyId, int $roomTypeId): array
{
    return array_map('intval', array_column(rows('SELECT amenity_id FROM room_type_amenities WHERE property_id = ? AND room_type_id = ?', [$propertyId, $roomTypeId]), 'amenity_id'));
}

function set_room_type_amenities(int $propertyId, int $roomTypeId, array $ids): void
{
    $valid = array_map('intval', array_column(rows('SELECT id FROM amenities WHERE is_active = 1'), 'id'));
    $ids = array_values(array_intersect(array_unique(array_map('intval', $ids)), $valid));
    q('DELETE FROM room_type_amenities WHERE property_id = ? AND room_type_id = ?', [$propertyId, $roomTypeId]);
    foreach ($ids as $a) insert('room_type_amenities', ['property_id' => $propertyId, 'room_type_id' => $roomTypeId, 'amenity_id' => $a]);
}

// Saves a new order for rows of a tenant table: $ids in the wanted order. Ignores ids from other properties.
function save_order(string $table, int $propertyId, array $ids, string $extraWhere = '', array $extraArgs = []): void
{
    assert_tenant_table($table);
    $n = 0;
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        q("UPDATE `$table` SET sort_order = ? WHERE id = ? AND property_id = ?" . ($extraWhere ? " AND $extraWhere" : ''), [$n++, $id, $propertyId, ...$extraArgs]);
    }
}
