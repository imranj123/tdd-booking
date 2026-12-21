<?php
declare(strict_types=1);

// Add-ons (airport pickup, breakfast, tours…). Priced by the engine after the room discount, before service charge/VAT.

const ADDON_PRICING = ['per_booking' => 'Per booking', 'per_night' => 'Per night', 'per_guest' => 'Per guest', 'per_guest_night' => 'Per guest per night', 'per_item' => 'Per item (guest picks quantity)'];
const ADDON_PRICE_SUFFIX = ['per_booking' => '', 'per_night' => ' / night', 'per_guest' => ' / guest', 'per_guest_night' => ' / guest / night', 'per_item' => ' each'];
function addon_price_suffix(string $type): string { return ADDON_PRICE_SUFFIX[$type] === '' ? '' : ' ' . t(trim(ADDON_PRICE_SUFFIX[$type])); }

function active_addons(int $pid): array
{
    $out = [];
    foreach (rows('SELECT * FROM addons WHERE property_id = ? AND is_active = 1 ORDER BY sort_order, id', [$pid]) as $a) $out[(int)$a['id']] = $a;
    return $out;
}

function addon_info_fields(array $a): array { return $a['info_fields'] ? (json_decode((string)$a['info_fields'], true) ?: []) : []; }

// Add-ons that can be offered for this stay (room types, dates, lead time).
function addon_offerable(array $p, array $a, string $in, array $rtIds, bool $enforceLead = true, ?int $nights = null): ?string
{
    if ($nights !== null && (int)($a['min_nights'] ?? 0) > $nights) return 'Only for stays of ' . (int)$a['min_nights'] . ' nights or more.';
    $types = $a['room_type_ids'] ? array_map('intval', json_decode((string)$a['room_type_ids'], true) ?: []) : null;
    if ($types !== null && !array_intersect($types, array_map('intval', $rtIds))) return 'Not available with the rooms you chose.';
    if ($a['available_from'] && $in < $a['available_from'] || $a['available_to'] && $in > $a['available_to']) return 'Not available for these dates.';
    if ($enforceLead && (int)$a['lead_hours'] > 0) {
        $tz = new DateTimeZone($p['timezone'] ?: 'Asia/Colombo');
        $arrive = new DateTimeImmutable($in . ' ' . substr($p['check_in_time'] ?: '14:00:00', 0, 8), $tz);
        if ($arrive->getTimestamp() - time() < (int)$a['lead_hours'] * 3600) return 'Must be booked at least ' . (int)$a['lead_hours'] . ' hours before arrival.';
    }
    return null;
}

/**
 * Prices the chosen add-ons. $sel = [addon_id => ['qty' => n, 'info' => [label => text]]] (qty 0 = not chosen).
 * Returns ['lines' => [...], 'total' => cents, 'taxable' => cents, 'errors' => [addon_id => message]].
 */
function addons_price(array $p, string $in, string $out, int $guests, array $rtIds, array $sel, bool $enforceLead = true, ?int $unusedNights = null): array
{
    $all = active_addons((int)$p['id']);
    $nights = count(date_range($in, $out));
    $res = ['lines' => [], 'total' => 0, 'taxable' => 0, 'errors' => []];
    foreach ($sel as $id => $s) {
        $id = (int)$id;
        $qty = (int)(is_array($s) ? ($s['qty'] ?? 0) : $s);
        if ($qty <= 0) continue;
        $a = $all[$id] ?? null;
        if (!$a) { $res['errors'][$id] = 'This extra is no longer available.'; continue; }
        if ($err = addon_offerable($p, $a, $in, $rtIds, $enforceLead, $nights)) { $res['errors'][$id] = $a['name'] . ': ' . $err; continue; }
        $qty = $a['pricing_type'] === 'per_item' ? $qty : 1;
        if ($qty > max(1, (int)$a['max_quantity'])) { $res['errors'][$id] = $a['name'] . ': at most ' . (int)$a['max_quantity'] . '.'; continue; }
        $info = [];
        foreach (addon_info_fields($a) as $label) {
            $v = trim((string)(is_array($s) ? ($s['info'][$label] ?? '') : ''));
            if ($v === '') { $res['errors'][$id] = $a['name'] . ': please fill in ' . mb_strtolower($label) . '.'; break; }
            $info[$label] = mb_substr($v, 0, 200);
        }
        if (isset($res['errors'][$id])) continue;
        $mult = match ($a['pricing_type']) { 'per_night' => $nights, 'per_guest' => $guests, 'per_guest_night' => $guests * $nights, 'per_item' => $qty, default => 1 };
        $total = to_cents($a['price']) * $mult;
        $res['lines'][] = ['addon_id' => $id, 'name' => $a['name'], 'pricing_type' => $a['pricing_type'], 'unit_price' => $a['price'], 'quantity' => $qty,
            'multiplier' => $mult, 'total' => from_cents($total), 'taxable' => (int)$a['taxable'], 'info' => $info];
        $res['total'] += $total;
        if ($a['taxable']) $res['taxable'] += $total;
    }
    return $res;
}

function addon_unit_text(array $l, int $nights, int $guests): string
{
    return match ($l['pricing_type']) {
        'per_night' => tn($nights, '{n} night', '{n} nights'),
        'per_guest' => tn($guests, '{n} guest', '{n} guests'),
        'per_guest_night' => tn($guests, '{n} guest', '{n} guests') . ' × ' . tn($nights, '{n} night', '{n} nights'),
        'per_item' => '× ' . (int)$l['quantity'],
        default => t('per booking'),
    };
}

// Add-on selection from a query/POST array: addons[id][qty], addons[id][info][Label].
function addon_selection_from(array $in): array
{
    $out = [];
    foreach (is_array($in['addons'] ?? null) ? $in['addons'] : [] as $id => $s) {
        if (!is_numeric($id) || !is_array($s)) continue;
        $qty = (int)($s['qty'] ?? 0);
        if ($qty <= 0) continue;
        $info = [];
        foreach (is_array($s['info'] ?? null) ? $s['info'] : [] as $k => $v) if (is_string($k) && is_string($v)) $info[mb_substr($k, 0, 60)] = mb_substr(trim($v), 0, 200);
        $out[(int)$id] = ['qty' => min($qty, 50), 'info' => $info];
    }
    return $out;
}

function addon_defs(array $roomTypes): array
{
    return [
        'name' => ['label' => 'Name', 'required' => true, 'maxlen' => 120],
        'description' => ['label' => 'Description', 'type' => 'textarea', 'rows' => 3, 'maxlen' => 2000],
        'price' => ['label' => 'Price', 'type' => 'decimal', 'required' => true, 'min' => 0, 'max' => 99999999],
        'pricing_type' => ['label' => 'Charged', 'type' => 'select', 'options' => ADDON_PRICING, 'required' => true],
        'max_quantity' => ['label' => 'Maximum quantity', 'type' => 'int', 'min' => 1, 'max' => 50, 'default' => 1, 'help' => 'For per-item add-ons (e.g. 3 vehicles).'],
        'info_fields_text' => ['label' => 'Ask the guest for', 'maxlen' => 255, 'placeholder' => 'Flight number, Arrival time, Pickup location', 'help' => 'Comma-separated. Leave empty if nothing is needed.'],
        'lead_hours' => ['label' => 'Book at least (hours before arrival)', 'type' => 'int', 'min' => 0, 'max' => 2000, 'default' => 0],
        'min_nights' => ['label' => 'Only for stays of at least (nights)', 'type' => 'int', 'min' => 0, 'max' => 365, 'default' => 0, 'help' => '0 = any stay length.'],
        'offer_after_booking' => ['label' => 'Guests can also add it after booking (on their booking page)', 'type' => 'checkbox'],
        'available_from' => ['label' => 'Available for check-ins from', 'type' => 'date'],
        'available_to' => ['label' => 'Available for check-ins until', 'type' => 'date'],
        'taxable' => ['label' => 'Service charge and VAT apply', 'type' => 'checkbox'],
        'is_active' => ['label' => 'Offer to guests', 'type' => 'checkbox'],
    ];
}

/** Adds an add-on to an existing booking (owner). Recalculates totals with the booking's own tax rates. */
function booking_addon_add(array $b, array $line): array
{
    insert('booking_addons', ['property_id' => $b['property_id'], 'booking_id' => $b['id'], 'addon_id' => $line['addon_id'], 'name' => $line['name'], 'pricing_type' => $line['pricing_type'],
        'unit_price' => $line['unit_price'], 'quantity' => $line['multiplier'] ?? $line['quantity'], 'total' => $line['total'], 'taxable' => $line['taxable'],
        'info' => $line['info'] ? e_json($line['info']) : null, 'service_date' => $b['check_in'], 'created_at' => now()]);
    return booking_addons_retotal($b, $line['taxable'] ? to_cents($line['total']) : 0, to_cents($line['total']), 'booking.addon_added', $line['name']);
}

function booking_addon_remove(array $b, int $lineId): array
{
    $l = row('SELECT * FROM booking_addons WHERE id = ? AND property_id = ? AND booking_id = ?', [$lineId, $b['property_id'], $b['id']]);
    if (!$l) return $b;
    q('DELETE FROM booking_addons WHERE id = ? AND property_id = ?', [$lineId, $b['property_id']]);
    return booking_addons_retotal($b, $l['taxable'] ? -to_cents($l['total']) : 0, -to_cents($l['total']), 'booking.addon_removed', $l['name']);
}

function booking_addons_retotal(array $b, int $taxableDelta, int $delta, string $action, string $name): array
{
    $pb = json_decode((string)$b['price_breakdown'], true) ?: [];
    $sign = $taxableDelta < 0 ? -1 : 1;
    $sc = $sign * percent_of(abs($taxableDelta), $pb['service_charge_percent'] ?? '0');
    $vat = $sign * percent_of(abs($taxableDelta + $sc), $pb['vat_percent'] ?? '0');
    $total = to_cents($b['total']) + $delta + $sc + $vat;
    $lines = rows('SELECT name, pricing_type, unit_price, quantity, total, taxable, info FROM booking_addons WHERE property_id = ? AND booking_id = ? ORDER BY id', [$b['property_id'], $b['id']]);
    $pb['addons'] = array_map(fn($l) => ['name' => $l['name'], 'pricing_type' => $l['pricing_type'], 'unit_price' => $l['unit_price'], 'quantity' => (int)$l['quantity'],
        'total' => $l['total'], 'taxable' => (int)$l['taxable'], 'info' => json_decode((string)$l['info'], true) ?: []], $lines);
    $pb['addons_total'] = from_cents(array_sum(array_map(fn($l) => to_cents($l['total']), $lines)));
    $pb['service_charge'] = from_cents(to_cents($b['service_charge']) + $sc);
    $pb['vat'] = from_cents(to_cents($b['vat']) + $vat);
    $pb['subtotal'] = from_cents(to_cents($pb['subtotal'] ?? $b['subtotal']) + $delta);
    $pb['total'] = from_cents($total);
    $pb['balance_due'] = from_cents(max(0, $total - to_cents($b['deposit_due'])));
    update_where('bookings', ['addons_total' => $pb['addons_total'], 'subtotal' => $pb['subtotal'], 'service_charge' => $pb['service_charge'], 'vat' => $pb['vat'],
        'taxes' => from_cents(to_cents($pb['service_charge']) + to_cents($pb['vat'])), 'total' => $pb['total'], 'balance_due' => $pb['balance_due'],
        'price_breakdown' => e_json($pb), 'updated_at' => now()], 'id = ? AND property_id = ?', [$b['id'], $b['property_id']]);
    $b2 = reload_booking($b);
    q("UPDATE bookings SET payment_status = ? WHERE id = ? AND property_id = ?", [payment_status_for($b2['amount_paid'], $b2['deposit_due'], $b2['total']), $b['id'], $b['property_id']]);
    log_activity($action, ['property_id' => (int)$b['property_id'], 'entity_type' => 'booking', 'entity_id' => (int)$b['id'],
        'meta' => ['reference' => $b['reference'], 'addon' => $name, 'old_total' => $b['total'], 'new_total' => $pb['total']]]);
    return reload_booking($b);
}

function booking_addon_rows(array $b): array
{
    return rows('SELECT * FROM booking_addons WHERE property_id = ? AND booking_id = ? ORDER BY id', [$b['property_id'], $b['id']]);
}
