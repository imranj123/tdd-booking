<?php
declare(strict_types=1);

// Pricing engine: the single source of truth for what a stay costs. Always recalculated on the server.
// All maths is in integer cents (no floats). Percentages are applied to line totals and rounded half-up to the cent:
//   subtotal       = sum of rooms (nightly rates + extra adult/child charges)
//   service_charge = subtotal × service_charge_percent
//   vat            = (subtotal + service_charge) × vat_percent
//   total          = subtotal + service_charge + vat
//   deposit_due    = none → 0 | percent → total × deposit_percent | full → total
//   balance_due    = total − deposit_due

// "12345.67" → 1234567. Accepts DECIMAL strings, ints or null.
function to_cents($v): int
{
    $s = trim((string)($v ?? '0'));
    if ($s === '') return 0;
    if (!preg_match('/^(-?)(\d+)(?:\.(\d{0,2})\d*)?$/', $s, $m)) throw new InvalidArgumentException("Not an amount: $s");
    $c = (int)$m[2] * 100 + (int)str_pad($m[3] ?? '', 2, '0');
    return $m[1] === '-' ? -$c : $c;
}

function from_cents(int $c): string
{
    $sign = $c < 0 ? '-' : '';
    $c = abs($c);
    return $sign . intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
}

// $cents × percent (a DECIMAL(5,2) string like "18.00"), rounded half-up to the cent.
function percent_of(int $cents, $percent): int
{
    $bp = to_cents($percent); // 18.00% → 1800 basis points
    $x = $cents * $bp;
    return intdiv($x + ($x >= 0 ? 5000 : -5000), 10000);
}

// Price of one room of a type for the stay, with its guests.
function price_room(array $property, array $roomType, string $in, string $out, int $adults, int $children): array
{
    $plan = rate_plan($property, $roomType, $in, $out);
    $base = max(0, (int)($roomType['base_occupancy'] ?? 2));
    $extraAdults = max(0, $adults - $base);
    $extraChildren = max(0, $children - max(0, $base - $adults));
    $adultRate = to_cents($roomType['extra_adult_rate']);
    $childRate = to_cents($roomType['extra_child_rate']);
    $nights = [];
    $ratesTotal = 0;
    foreach ($plan as $d => $n) {
        $nights[$d] = ['rate' => $n['rate'], 'season' => $n['season'], 'weekend' => $n['weekend']];
        $ratesTotal += to_cents($n['rate']);
    }
    $extras = count($plan) * ($extraAdults * $adultRate + $extraChildren * $childRate);
    return [
        'room_type_id' => (int)$roomType['id'], 'name' => $roomType['name'], 'adults' => $adults, 'children' => $children,
        'nights' => $nights, 'rates_total' => from_cents($ratesTotal),
        'extra_adults' => $extraAdults, 'extra_children' => $extraChildren,
        'extra_adult_rate' => from_cents($adultRate), 'extra_child_rate' => from_cents($childRate),
        'extras_total' => from_cents($extras), 'line_total' => from_cents($ratesTotal + $extras),
    ];
}

/**
 * Prices a whole booking. $rooms = list of ['room_type' => row, 'adults' => n, 'children' => n].
 * Returns the full breakdown (stored as bookings.price_breakdown).
 */
function price_booking(array $property, string $in, string $out, array $rooms): array
{
    $lines = [];
    $sub = 0;
    foreach ($rooms as $r) {
        $line = price_room($property, $r['room_type'], $in, $out, (int)$r['adults'], (int)$r['children']);
        $lines[] = $line;
        $sub += to_cents($line['line_total']);
    }
    $service = percent_of($sub, $property['service_charge_percent'] ?? '0');
    $vat = percent_of($sub + $service, $property['vat_percent'] ?? '0');
    $total = $sub + $service + $vat;
    $deposit = match ($property['deposit_type'] ?? 'full') {
        'none' => 0,
        'percent' => min($total, percent_of($total, $property['deposit_percent'] ?? '0')),
        default => $total,
    };
    return [
        'currency' => $property['currency'] ?: 'LKR',
        'check_in' => $in, 'check_out' => $out, 'nights' => count(date_range($in, $out)),
        'rooms' => $lines,
        'subtotal' => from_cents($sub),
        'service_charge_percent' => (string)($property['service_charge_percent'] ?? '0.00'), 'service_charge' => from_cents($service),
        'vat_percent' => (string)($property['vat_percent'] ?? '0.00'), 'vat' => from_cents($vat),
        'total' => from_cents($total),
        'deposit_type' => $property['deposit_type'] ?? 'full', 'deposit_percent' => $property['deposit_percent'] ?? null,
        'deposit_due' => from_cents($deposit), 'balance_due' => from_cents($total - $deposit),
    ];
}

// Price breakdown table (guest pages, later emails and the dashboard).
function price_breakdown_html(array $pb): string
{
    $cur = $pb['currency'];
    $m = fn($v) => h(money($v, $cur));
    $o = '<table class="breakdown"><tbody>';
    foreach ($pb['rooms'] as $r) {
        $nights = count($r['nights']);
        $o .= '<tr class="br-room"><th scope="row">' . h($r['name']) . '<small>' . (int)$r['adults'] . ' adult' . ($r['adults'] == 1 ? '' : 's')
            . ($r['children'] ? ', ' . (int)$r['children'] . ' child' . ($r['children'] == 1 ? '' : 'ren') : '') . ' · ' . $nights . ' night' . ($nights === 1 ? '' : 's') . '</small></th><td>' . $m($r['line_total']) . '</td></tr>';
        foreach ($r['nights'] as $d => $n) {
            $o .= '<tr class="br-night"><th scope="row">' . h(date('D j M', strtotime($d))) . ($n['season'] ? ' · ' . h($n['season']) : '') . ($n['weekend'] ? ' · weekend' : '') . '</th><td>' . $m($n['rate']) . '</td></tr>';
        }
        if ($r['extra_adults']) $o .= '<tr class="br-night"><th scope="row">Extra adult × ' . (int)$r['extra_adults'] . ' × ' . $nights . ' nights</th><td>' . $m(from_cents(to_cents($r['extra_adult_rate']) * $r['extra_adults'] * $nights)) . '</td></tr>';
        if ($r['extra_children']) $o .= '<tr class="br-night"><th scope="row">Extra child × ' . (int)$r['extra_children'] . ' × ' . $nights . ' nights</th><td>' . $m(from_cents(to_cents($r['extra_child_rate']) * $r['extra_children'] * $nights)) . '</td></tr>';
    }
    $o .= '<tr class="br-sub"><th scope="row">Subtotal</th><td>' . $m($pb['subtotal']) . '</td></tr>';
    if (to_cents($pb['service_charge'])) $o .= '<tr><th scope="row">Service charge ' . h(pct($pb['service_charge_percent'])) . '</th><td>' . $m($pb['service_charge']) . '</td></tr>';
    if (to_cents($pb['vat'])) $o .= '<tr><th scope="row">VAT ' . h(pct($pb['vat_percent'])) . '</th><td>' . $m($pb['vat']) . '</td></tr>';
    $o .= '<tr class="br-total"><th scope="row">Total</th><td>' . $m($pb['total']) . '</td></tr>';
    if ($pb['deposit_type'] !== 'full') {
        $o .= '<tr class="br-due"><th scope="row">' . ($pb['deposit_type'] === 'none' ? 'Due now' : 'Deposit due now (' . h(pct($pb['deposit_percent'])) . ')') . '</th><td>' . $m($pb['deposit_due']) . '</td></tr>';
        $o .= '<tr><th scope="row">Balance at the property</th><td>' . $m($pb['balance_due']) . '</td></tr>';
    } else {
        $o .= '<tr class="br-due"><th scope="row">Due now</th><td>' . $m($pb['deposit_due']) . '</td></tr>';
    }
    return $o . '</tbody></table>';
}
