<?php
declare(strict_types=1);

// Promo codes and automatic deals. Discounts apply to the room subtotal (rates + extra guests/beds) before
// add-ons, service charge and VAT. Only one discount applies unless the property allows a code + deal together.

const PROMO_KINDS = ['code' => 'Promo code', 'early_bird' => 'Early bird (automatic)', 'last_minute' => 'Last minute (automatic)', 'long_stay' => 'Long stay (automatic)', 'returning' => 'Returning guest (automatic)'];
const PROMO_TYPES = ['percent' => 'Percent off', 'fixed' => 'Fixed amount off', 'free_nights' => 'Free nights (stay X, pay Y)'];

function normalize_code(string $c): string { return strtoupper(preg_replace('/\s+/', '', $c)); }

function promo_used_count(array $promo, ?string $email = null): int
{
    $sql = "SELECT COUNT(*) FROM promotion_uses WHERE property_id = ? AND promotion_id = ? AND status = 'used'";
    $args = [$promo['property_id'], $promo['id']];
    if ($email !== null) { $sql .= ' AND email = ?'; $args[] = mb_strtolower($email); }
    return (int)val($sql, $args);
}

/**
 * Checks one promotion against a stay. $ctx: check_in, check_out, nights, lines (price_room results), rooms_total (cents),
 * email, today. Returns [discount cents, error or null].
 */
function promo_check(array $promo, array $ctx): array
{
    if (!$promo['is_active']) return [0, 'This code is no longer active.'];
    $in = $ctx['check_in'];
    $today = $ctx['today'];
    if ($promo['stay_from'] && $in < $promo['stay_from'] || $promo['stay_to'] && $in > $promo['stay_to']) return [0, 'This code is not valid for your stay dates.'];
    if ($promo['book_from'] && $today < $promo['book_from'] || $promo['book_to'] && $today > $promo['book_to']) return [0, 'This code has expired or is not valid yet.'];
    if ($promo['min_nights'] && $ctx['nights'] < (int)$promo['min_nights']) return [0, 'This code needs a stay of at least ' . (int)$promo['min_nights'] . ' nights.'];
    if ($promo['min_value'] !== null && $ctx['rooms_total'] < to_cents($promo['min_value'])) return [0, 'This code needs a booking of at least ' . money($promo['min_value'], $ctx['currency'] ?? 'LKR') . '.'];
    $lead = (int)round((strtotime($in) - strtotime($today)) / 86400);
    $t = (int)$promo['threshold_days'];
    if ($promo['kind'] === 'early_bird' && $lead < $t) return [0, 'Book at least ' . $t . ' days ahead.'];
    if ($promo['kind'] === 'last_minute' && $lead > $t) return [0, 'Only for stays within ' . $t . ' days.'];
    if ($promo['kind'] === 'long_stay' && $ctx['nights'] < $t) return [0, 'Only for stays of ' . $t . ' nights or more.'];
    if ($promo['kind'] === 'returning' && !is_returning_guest((int)$promo['property_id'], (string)($ctx['email'] ?? ''), $today)) return [0, 'Only for guests who have stayed with us before.'];
    if ($promo['max_uses'] !== null && promo_used_count($promo) >= (int)$promo['max_uses']) return [0, 'This code has been fully used.'];
    if ($promo['max_uses_per_email'] !== null && ($ctx['email'] ?? '') !== '' && promo_used_count($promo, $ctx['email']) >= (int)$promo['max_uses_per_email']) return [0, 'You have already used this code.'];
    $types = $promo['room_type_ids'] ? array_map('intval', json_decode((string)$promo['room_type_ids'], true) ?: []) : null;
    $eligible = array_values(array_filter($ctx['lines'], fn($l) => $types === null || in_array((int)$l['room_type_id'], $types, true)));
    if (!$eligible) return [0, 'This code does not apply to the rooms you chose.'];
    $base = array_sum(array_map(fn($l) => to_cents($l['line_total']), $eligible));
    $d = 0;
    switch ($promo['discount_type']) {
        case 'percent': $d = percent_of($base, $promo['value'] ?? '0'); break;
        case 'fixed': $d = min($base, to_cents($promo['value'] ?? '0')); break;
        case 'free_nights':
            $x = (int)$promo['stay_nights'];
            $y = (int)$promo['pay_nights'];
            if ($x < 1 || $y >= $x) break;
            foreach ($eligible as $l) {
                $rates = array_map(fn($n) => to_cents($n['rate']), array_values($l['nights']));
                $free = intdiv(count($rates), $x) * ($x - $y);
                sort($rates);
                $d += array_sum(array_slice($rates, 0, $free));
            }
            if ($d === 0) return [0, 'Stay at least ' . $x . ' nights to get ' . ($x - $y) . ' free.'];
            break;
    }
    return $d > 0 ? [min($d, $base), null] : [0, 'This code does not apply to this stay.'];
}

/**
 * Works out the discount for a stay. Returns ['discount' => cents, 'items' => [[id, name, code, cents]], 'error' => ?string, 'note' => ?string].
 */
function promo_evaluate(array $p, array $ctx, ?string $code): array
{
    $pid = (int)$p['id'];
    $ctx['currency'] = $p['currency'];
    $best = null;
    foreach (rows("SELECT * FROM promotions WHERE property_id = ? AND kind <> 'code' AND is_active = 1 ORDER BY id", [$pid]) as $deal) {
        [$d] = promo_check($deal, $ctx);
        if ($d > 0 && (!$best || $d > $best[1])) $best = [$deal, $d];
    }
    $out = ['discount' => 0, 'items' => [], 'error' => null, 'note' => null];
    $codeHit = null;
    if ($code !== null && ($code = normalize_code($code)) !== '') {
        $promo = row("SELECT * FROM promotions WHERE property_id = ? AND kind = 'code' AND code = ?", [$pid, $code]);
        if (!$promo) $out['error'] = 'We don\'t recognise that code.';
        else {
            [$d, $err] = promo_check($promo, $ctx);
            if ($err) $out['error'] = $err;
            else $codeHit = [$promo, $d];
        }
    }
    $pick = [];
    if ($codeHit && $best && $p['allow_deal_stacking']) $pick = [$codeHit, $best];
    elseif ($codeHit && $best) {
        $pick = [$codeHit[1] >= $best[1] ? $codeHit : $best];
        if ($best[1] > $codeHit[1]) $out['note'] = 'A better offer (' . $best[0]['name'] . ') is already applied, so the code was not used.';
    } elseif ($codeHit) $pick = [$codeHit];
    elseif ($best) $pick = [$best];
    $left = $ctx['rooms_total'];
    foreach ($pick as [$promo, $d]) {
        $d = min($d, $left);
        if ($d <= 0) continue;
        $left -= $d;
        $out['discount'] += $d;
        $out['items'][] = ['id' => (int)$promo['id'], 'name' => $promo['name'], 'code' => $promo['code'], 'kind' => $promo['kind'], 'amount' => from_cents($d)];
    }
    return $out;
}

function promo_defs(array $roomTypes): array
{
    return [
        'kind' => ['label' => 'Type', 'type' => 'select', 'options' => promo_kinds_for(tenant_id()), 'required' => true, 'help' => feature_on('returning_guests', tenant_id()) ? 'Returning guest: applied automatically when the guest\'s email had an earlier stay here that has ended.' : null],
        'code' => ['label' => 'Code', 'maxlen' => 40, 'placeholder' => 'SUMMER10', 'help' => 'Only for promo codes. Not case sensitive.'],
        'name' => ['label' => 'Name guests see', 'required' => true, 'maxlen' => 120, 'placeholder' => '10% off summer stays'],
        'discount_type' => ['label' => 'Discount', 'type' => 'select', 'options' => PROMO_TYPES, 'required' => true],
        'value' => ['label' => 'Percent or amount', 'type' => 'decimal', 'min' => 0.01, 'max' => 99999999, 'help' => 'For percent and fixed discounts.'],
        'stay_nights' => ['label' => 'Stay (nights)', 'type' => 'int', 'min' => 2, 'max' => 30, 'help' => 'Free nights: e.g. stay 4 …'],
        'pay_nights' => ['label' => 'Pay (nights)', 'type' => 'int', 'min' => 1, 'max' => 29, 'help' => '… pay 3. The cheapest nights are free.'],
        'threshold_days' => ['label' => 'Days / nights for automatic deals', 'type' => 'int', 'min' => 1, 'max' => 730, 'help' => 'Early bird: booked at least this many days ahead. Last minute: at most. Long stay: at least this many nights.'],
        'stay_from' => ['label' => 'Check-in from', 'type' => 'date'],
        'stay_to' => ['label' => 'Check-in until', 'type' => 'date'],
        'book_from' => ['label' => 'Book from', 'type' => 'date'],
        'book_to' => ['label' => 'Book until', 'type' => 'date'],
        'min_nights' => ['label' => 'Minimum nights', 'type' => 'int', 'min' => 1, 'max' => 30],
        'min_value' => ['label' => 'Minimum room total', 'type' => 'decimal', 'min' => 0, 'max' => 99999999],
        'max_uses' => ['label' => 'Maximum uses in total', 'type' => 'int', 'min' => 1, 'max' => 1000000],
        'max_uses_per_email' => ['label' => 'Maximum uses per guest email', 'type' => 'int', 'min' => 1, 'max' => 1000],
        'is_active' => ['label' => 'Active', 'type' => 'checkbox'],
    ];
}

function validate_promo(array $data, array $rtIdsIn, ?int $id, int $pid): array
{
    $e = [];
    if ($data['kind'] === 'code') {
        $data['code'] = normalize_code((string)$data['code']);
        if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $data['code'])) $e['code'] = 'Use 3–40 letters, numbers, - or _.';
        elseif (val('SELECT id FROM promotions WHERE property_id = ? AND code = ? AND id <> ?', [$pid, $data['code'], $id ?? 0])) $e['code'] = 'You already have this code.';
    } else {
        $data['code'] = null;
        if (!$data['threshold_days']) $e['threshold_days'] = 'Enter the days or nights for this deal.';
    }
    if ($data['discount_type'] === 'free_nights') {
        if (!$data['stay_nights'] || !$data['pay_nights'] || $data['pay_nights'] >= $data['stay_nights']) $e['pay_nights'] = 'Pay nights must be fewer than stay nights.';
        $data['value'] = null;
    } else {
        if ($data['value'] === null) $e['value'] = 'Enter the discount.';
        elseif ($data['discount_type'] === 'percent' && (float)$data['value'] > 100) $e['value'] = 'At most 100%.';
        $data['stay_nights'] = $data['pay_nights'] = null;
    }
    if ($data['stay_from'] && $data['stay_to'] && $data['stay_to'] < $data['stay_from']) $e['stay_to'] = 'Must be after the start.';
    if ($data['book_from'] && $data['book_to'] && $data['book_to'] < $data['book_from']) $e['book_to'] = 'Must be after the start.';
    $ids = array_values(array_unique(array_map('intval', array_filter($rtIdsIn, 'is_numeric'))));
    $valid = array_map('intval', array_column(rows('SELECT id FROM room_types WHERE property_id = ?', [$pid]), 'id'));
    $ids = array_values(array_intersect($ids, $valid));
    $data['room_type_ids'] = $ids ? e_json($ids) : null;
    return [$data, $e];
}

// Usage rows follow the booking: held at checkout, used when confirmed, released on cancel/expiry.
function promo_uses_set(array $b, string $status): void
{
    q('UPDATE promotion_uses SET status = ? WHERE property_id = ? AND booking_id = ? AND status <> ?', [$status, $b['property_id'], $b['id'], $status]);
}
