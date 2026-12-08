<?php
declare(strict_types=1);

// Price resolver: the single place that decides a room type's rate and minimum stay for a night.
// Every function takes the property id explicitly and filters by it, so it is safe on public pages too.

const WEEKDAY_NAMES = [0 => 'Sunday', 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday'];
const DEFAULT_WEEKEND_NIGHTS = [5, 6]; // Friday and Saturday nights

// Weekday numbers (0 = Sunday) whose night counts as a weekend night.
function weekend_nights(array $property): array
{
    $raw = $property['weekend_nights'] ?? null;
    if ($raw === null || $raw === '') return DEFAULT_WEEKEND_NIGHTS;
    $v = json_decode((string)$raw, true);
    if (!is_array($v)) return DEFAULT_WEEKEND_NIGHTS;
    return array_values(array_unique(array_filter(array_map('intval', $v), fn($d) => $d >= 0 && $d <= 6)));
}

function is_weekend_night(array $property, string $date): bool
{
    return in_array((int)date('w', strtotime($date)), weekend_nights($property), true);
}

function valid_date(string $d): bool
{
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
}

function add_days(string $date, int $n): string { return date('Y-m-d', strtotime("$date $n day")); }

// Every date from $from up to but not including $to.
function date_range(string $from, string $to): array
{
    $out = [];
    for ($d = $from; $d < $to; $d = add_days($d, 1)) $out[] = $d;
    return $out;
}

// Seasons for one room type (its own + "all room types") overlapping [$from, $to). Specific seasons first.
function seasons_between(int $propertyId, int $roomTypeId, string $from, string $to): array
{
    return rows('SELECT * FROM rate_seasons WHERE property_id = ? AND (room_type_id = ? OR room_type_id IS NULL)
                 AND start_date < ? AND end_date >= ? ORDER BY room_type_id IS NULL, start_date', [$propertyId, $roomTypeId, $to, $from]);
}

/**
 * Rate plan for the nights [$from, $to): date => [rate, season, season_id, weekend, min_nights].
 * nightlyRate = season ? (weekend night and weekend_rate set ? weekend_rate : nightly_rate) : base_rate.
 * Rates are DECIMAL strings, never floats.
 */
function rate_plan(array $property, array $roomType, string $from, string $to): array
{
    if ((int)$roomType['property_id'] !== (int)$property['id']) throw new LogicException('Room type belongs to another property.');
    $seasons = seasons_between((int)$property['id'], (int)$roomType['id'], $from, $to);
    $weekend = weekend_nights($property);
    $out = [];
    foreach (date_range($from, $to) as $d) {
        $season = null;
        foreach ($seasons as $s) if ($s['start_date'] <= $d && $s['end_date'] >= $d) { $season = $s; break; }
        $isWeekend = in_array((int)date('w', strtotime($d)), $weekend, true);
        if ($season) $rate = $isWeekend && $season['weekend_rate'] !== null ? $season['weekend_rate'] : $season['nightly_rate'];
        else $rate = $roomType['base_rate'];
        $out[$d] = ['rate' => number_format((float)$rate, 2, '.', ''), 'season' => $season['name'] ?? null, 'season_id' => $season ? (int)$season['id'] : null,
            'weekend' => $isWeekend, 'min_nights' => $season ? max(1, (int)$season['min_nights']) : 1];
    }
    return $out;
}

function nightly_rate(array $property, array $roomType, string $date): string
{
    return rate_plan($property, $roomType, $date, add_days($date, 1))[$date]['rate'];
}

// Minimum stay comes from the season of the CHECK-IN night only.
function min_nights(array $property, array $roomType, string $checkIn): int
{
    return rate_plan($property, $roomType, $checkIn, add_days($checkIn, 1))[$checkIn]['min_nights'];
}

/* ---------- Seasons ---------- */

function season_defs(array $roomTypes): array
{
    $opts = ['' => 'All room types'];
    foreach ($roomTypes as $rt) $opts[(string)$rt['id']] = $rt['name'];
    return [
        'name' => ['label' => 'Season name', 'required' => true, 'maxlen' => 100, 'placeholder' => 'High season'],
        'room_type_id' => ['label' => 'Room type', 'type' => 'select', 'options' => $opts],
        'start_date' => ['label' => 'First night', 'type' => 'date', 'required' => true],
        'end_date' => ['label' => 'Last night', 'type' => 'date', 'required' => true, 'help' => 'The season covers this night too.'],
        'nightly_rate' => ['label' => 'Nightly rate', 'type' => 'decimal', 'required' => true, 'min' => 0.01, 'max' => 99999999],
        'weekend_rate' => ['label' => 'Weekend night rate', 'type' => 'decimal', 'min' => 0.01, 'max' => 99999999, 'help' => 'Leave empty to use the nightly rate every night.'],
        'min_nights' => ['label' => 'Minimum nights', 'type' => 'int', 'required' => true, 'min' => 1, 'max' => 30, 'default' => 1, 'help' => 'Applies when the stay starts in this season.'],
        'extra_adult_rate' => ['label' => 'Extra adult per night', 'type' => 'decimal', 'min' => 0, 'max' => 99999999, 'help' => 'Empty: use the room type rate.'],
        'extra_child_rate' => ['label' => 'Extra child per night', 'type' => 'decimal', 'min' => 0, 'max' => 99999999, 'help' => 'Empty: use the room type rate.'],
    ];
}

// Returns [data, errors]. $id = season being edited (excluded from the overlap check).
function validate_season(int $propertyId, array $in, ?int $id = null): array
{
    $roomTypes = rows('SELECT id, name FROM room_types WHERE property_id = ? ORDER BY sort_order, name', [$propertyId]);
    $names = ['name', 'room_type_id', 'start_date', 'end_date', 'nightly_rate', 'weekend_rate', 'min_nights', 'extra_adult_rate', 'extra_child_rate'];
    [$data, $errors] = validate_fields(season_defs($roomTypes), $names, $in);
    $data['room_type_id'] = ($data['room_type_id'] ?? '') !== '' && $data['room_type_id'] !== null ? (int)$data['room_type_id'] : null;
    if (!isset($errors['start_date'], $errors['end_date']) && $data['start_date'] && $data['end_date'] && $data['end_date'] < $data['start_date']) {
        $errors['end_date'] = 'The last night must be on or after the first night.';
    }
    if (!$errors && $data['end_date'] > add_days($data['start_date'], 3 * 366)) $errors['end_date'] = 'Keep a season under 3 years.';
    if (!$errors) {
        $clash = season_overlap($propertyId, $data['room_type_id'], $data['start_date'], $data['end_date'], $id);
        if ($clash) {
            $errors['start_date'] = sprintf('These dates overlap "%s" (%s – %s, %s). Change the dates or edit that season.',
                $clash['name'], nice_date($clash['start_date']), nice_date($clash['end_date']), $clash['room_type_name'] ?? 'all room types');
        }
    }
    return [$data, $errors];
}

// Seasons may not overlap for the same room type. An "all room types" season overlaps every room type's seasons.
function season_overlap(int $propertyId, ?int $roomTypeId, string $start, string $end, ?int $exceptId = null): ?array
{
    return row('SELECT s.*, rt.name AS room_type_name FROM rate_seasons s LEFT JOIN room_types rt ON rt.id = s.room_type_id AND rt.property_id = s.property_id
                WHERE s.property_id = ? AND s.id <> ? AND s.start_date <= ? AND s.end_date >= ?
                AND (? IS NULL OR s.room_type_id IS NULL OR s.room_type_id = ?) ORDER BY s.start_date LIMIT 1',
        [$propertyId, $exceptId ?? 0, $end, $start, $roomTypeId, $roomTypeId]);
}
