<?php
declare(strict_types=1);

// Pricing engine: the single source of truth for what a stay costs. Always recalculated on the server.
// All maths is in integer cents (no floats). Percentages are applied to line totals and rounded half-up to the cent:
//   rooms_total    = sum of rooms (nightly rates + extra adult/child/bed charges; seasons may override extra rates)
//   discount       = best promo code / automatic deal (lib/promos.php), on the room total only
//   add-ons        = lib/addons.php; taxable ones join the tax base
//   subtotal       = rooms_total − discount + add-ons
//   service_charge = (rooms_total − discount + taxable add-ons) × service_charge_percent
//   vat            = (that base + service_charge) × vat_percent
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
function price_room(array $property, array $roomType, string $in, string $out, int $adults, int $children, int $extraBeds = 0, int $infants = 0): array
{
    $plan = rate_plan($property, $roomType, $in, $out);
    $seasons = [];
    foreach (seasons_between((int)$property['id'], (int)$roomType['id'], $in, $out) as $s) $seasons[(int)$s['id']] = $s;
    $base = max(0, (int)($roomType['base_occupancy'] ?? 2));
    $extraAdults = max(0, $adults - $base);
    $extraChildren = max(0, $children - max(0, $base - $adults));
    $bedRate = to_cents($roomType['extra_bed_rate'] ?? '0');
    $nights = [];
    $ratesTotal = $adultTotal = $childTotal = 0;
    foreach ($plan as $d => $n) {
        $s = $n['season_id'] ? ($seasons[$n['season_id']] ?? null) : null;
        // A season can override the extra adult / child rate; otherwise the room type's rate applies.
        $ar = to_cents($s && $s['extra_adult_rate'] !== null ? $s['extra_adult_rate'] : ($roomType['extra_adult_rate'] ?? '0'));
        $cr = to_cents($s && $s['extra_child_rate'] !== null ? $s['extra_child_rate'] : ($roomType['extra_child_rate'] ?? '0'));
        $nights[$d] = ['rate' => $n['rate'], 'season' => $n['season'], 'weekend' => $n['weekend']];
        $ratesTotal += to_cents($n['rate']);
        $adultTotal += $extraAdults * $ar;
        $childTotal += $extraChildren * $cr;
    }
    $bedsTotal = count($plan) * $extraBeds * $bedRate;
    $extras = $adultTotal + $childTotal + $bedsTotal;
    return [
        'room_type_id' => (int)$roomType['id'], 'name' => $roomType['name'], 'adults' => $adults, 'children' => $children, 'infants' => $infants,
        'nights' => $nights, 'rates_total' => from_cents($ratesTotal),
        'extra_adults' => $extraAdults, 'extra_children' => $extraChildren,
        'extra_adult_rate' => from_cents(to_cents($roomType['extra_adult_rate'] ?? '0')), 'extra_child_rate' => from_cents(to_cents($roomType['extra_child_rate'] ?? '0')),
        'extra_adults_total' => from_cents($adultTotal), 'extra_children_total' => from_cents($childTotal),
        'extra_beds' => $extraBeds, 'extra_bed_rate' => from_cents($bedRate), 'extra_beds_total' => from_cents($bedsTotal),
        'extras_total' => from_cents($extras), 'line_total' => from_cents($ratesTotal + $extras),
    ];
}

/**
 * Prices a whole booking. $rooms = list of ['room_type' => row, 'adults' => n, 'children' => n, 'extra_beds' => n, 'infants' => n].
 * Order: nightly rates → extra guests/beds → promo/deal discount → add-ons → service charge → VAT → deposit.
 * $opts: promo_code, email, today, addons (selection), enforce_lead (bool), guests.
 * Returns the full breakdown (stored as bookings.price_breakdown).
 */
function price_booking(array $property, string $in, string $out, array $rooms, array $opts = []): array
{
    $lines = [];
    $roomsTotal = 0;
    foreach ($rooms as $r) {
        $line = price_room($property, $r['room_type'], $in, $out, (int)$r['adults'], (int)$r['children'], (int)($r['extra_beds'] ?? 0), (int)($r['infants'] ?? 0));
        $lines[] = $line;
        $roomsTotal += to_cents($line['line_total']);
    }
    $nights = count(date_range($in, $out));
    $promo = promo_evaluate($property, ['check_in' => $in, 'check_out' => $out, 'nights' => $nights, 'lines' => $lines, 'rooms_total' => $roomsTotal,
        'email' => $opts['email'] ?? '', 'today' => $opts['today'] ?? property_today($property)], $opts['promo_code'] ?? null);
    $roomNet = $roomsTotal - $promo['discount'];
    $guests = $opts['guests'] ?? array_sum(array_map(fn($r) => (int)$r['adults'] + (int)$r['children'], $rooms));
    $ad = addons_price($property, $in, $out, (int)$guests, array_map(fn($r) => (int)$r['room_type']['id'], $rooms), $opts['addons'] ?? [], $opts['enforce_lead'] ?? true);
    $taxable = $roomNet + $ad['taxable'];
    $sub = $roomNet + $ad['total'];
    $service = percent_of($taxable, $property['service_charge_percent'] ?? '0');
    $vat = percent_of($taxable + $service, $property['vat_percent'] ?? '0');
    $total = $sub + $service + $vat;
    $deposit = match ($property['deposit_type'] ?? 'full') {
        'none' => 0,
        'percent' => min($total, percent_of($total, $property['deposit_percent'] ?? '0')),
        default => $total,
    };
    return [
        'currency' => $property['currency'] ?: 'LKR',
        'check_in' => $in, 'check_out' => $out, 'nights' => $nights,
        'rooms' => $lines, 'rooms_total' => from_cents($roomsTotal),
        'discount' => from_cents($promo['discount']), 'discounts' => $promo['items'], 'promo_error' => $promo['error'], 'promo_note' => $promo['note'],
        'addons' => $ad['lines'], 'addons_total' => from_cents($ad['total']), 'addon_errors' => $ad['errors'], 'guests' => (int)$guests,
        'subtotal' => from_cents($sub),
        'service_charge_percent' => (string)($property['service_charge_percent'] ?? '0.00'), 'service_charge' => from_cents($service),
        'vat_percent' => (string)($property['vat_percent'] ?? '0.00'), 'vat' => from_cents($vat),
        'total' => from_cents($total),
        'deposit_type' => $property['deposit_type'] ?? 'full', 'deposit_percent' => $property['deposit_percent'] ?? null,
        'deposit_due' => from_cents($deposit), 'balance_due' => from_cents($total - $deposit),
    ];
}

// Price breakdown table (guest pages, emails and the dashboard). Every line of the engine is shown.
function price_breakdown_html(array $pb): string
{
    $cur = $pb['currency'];
    $m = fn($v) => h(money($v, $cur));
    $o = '<table class="breakdown"><tbody>';
    foreach ($pb['rooms'] as $r) {
        $nights = count($r['nights']);
        $who = [tn((int)$r['adults'], '{n} adult', '{n} adults')];
        if ($r['children']) $who[] = tn((int)$r['children'], '{n} child', '{n} children');
        if (!empty($r['infants'])) $who[] = tn((int)$r['infants'], '{n} infant (free)', '{n} infants (free)');
        $o .= '<tr class="br-room"><th scope="row">' . h($r['name']) . '<small>' . h(implode(', ', $who) . ' · ' . tn($nights, '{n} night', '{n} nights')) . '</small></th><td>' . $m($r['line_total']) . '</td></tr>';
        foreach ($r['nights'] as $d => $n) {
            $o .= '<tr class="br-night"><th scope="row">' . h(ldate($d)) . ($n['season'] ? ' · ' . h($n['season']) : '') . ($n['weekend'] ? ' · ' . h(t('weekend')) : '') . '</th><td>' . $m($n['rate']) . '</td></tr>';
        }
        $adultT = $r['extra_adults_total'] ?? from_cents(to_cents($r['extra_adult_rate']) * $r['extra_adults'] * $nights);
        $childT = $r['extra_children_total'] ?? from_cents(to_cents($r['extra_child_rate']) * $r['extra_children'] * $nights);
        $x = fn(string $what, int $k) => h(t($what) . ' × ' . $k . ' × ' . tn($nights, '{n} night', '{n} nights'));
        if ($r['extra_adults'] && (float)$adultT > 0) $o .= '<tr class="br-night"><th scope="row">' . $x('Extra adult', (int)$r['extra_adults']) . '</th><td>' . $m($adultT) . '</td></tr>';
        if ($r['extra_children'] && (float)$childT > 0) $o .= '<tr class="br-night"><th scope="row">' . $x('Extra child', (int)$r['extra_children']) . '</th><td>' . $m($childT) . '</td></tr>';
        if (!empty($r['extra_beds'])) $o .= '<tr class="br-night"><th scope="row">' . $x('Extra bed', (int)$r['extra_beds']) . '</th><td>' . $m($r['extra_beds_total']) . '</td></tr>';
    }
    foreach ($pb['discounts'] ?? [] as $d) $o .= '<tr class="br-discount"><th scope="row">' . h($d['name']) . ($d['code'] ? ' <small>' . h(t('code {code}', ['code' => $d['code']])) . '</small>' : '') . '</th><td>−' . $m($d['amount']) . '</td></tr>';
    foreach ($pb['addons'] ?? [] as $a) {
        $o .= '<tr class="br-addon"><th scope="row">' . h($a['name']) . '<small>' . h(addon_unit_text($a, (int)$pb['nights'], (int)($pb['guests'] ?? 0))) . (empty($a['taxable']) ? ' · ' . h(t('no tax')) : '') . '</small></th><td>' . $m($a['total']) . '</td></tr>';
    }
    $o .= '<tr class="br-sub"><th scope="row">' . h(t('Subtotal')) . '</th><td>' . $m($pb['subtotal']) . '</td></tr>';
    if (to_cents($pb['service_charge'])) $o .= '<tr><th scope="row">' . h(t('Service charge')) . ' ' . h(pct($pb['service_charge_percent'])) . '</th><td>' . $m($pb['service_charge']) . '</td></tr>';
    if (to_cents($pb['vat'])) $o .= '<tr><th scope="row">' . h(t('VAT')) . ' ' . h(pct($pb['vat_percent'])) . '</th><td>' . $m($pb['vat']) . '</td></tr>';
    $o .= '<tr class="br-total"><th scope="row">' . h(t('Total')) . '</th><td>' . $m($pb['total']) . approx_html($pb['total'], $cur) . '</td></tr>';
    if ($pb['deposit_type'] !== 'full') {
        $o .= '<tr class="br-due"><th scope="row">' . h($pb['deposit_type'] === 'none' ? t('Due now') : t('Deposit due now ({pct})', ['pct' => pct($pb['deposit_percent'])])) . '</th><td>' . $m($pb['deposit_due']) . '</td></tr>';
        $o .= '<tr><th scope="row">' . h(t('Balance at the property')) . '</th><td>' . $m($pb['balance_due']) . '</td></tr>';
    } else {
        $o .= '<tr class="br-due"><th scope="row">' . h(t('Due now')) . '</th><td>' . $m($pb['deposit_due']) . '</td></tr>';
    }
    if (($GLOBALS['__display_cur'] ?? $cur) !== $cur && fx_rate($cur, $GLOBALS['__display_cur'])) {
        $o .= '<tr class="br-fx"><td colspan="2">' . h(t('Converted prices are approximate. You\'ll be charged {amount}.', ['amount' => money($pb['total'], $cur)])) . '</td></tr>';
    }
    return $o . '</tbody></table>';
}

// Short localised date: "Mi 20 Jan" (+ year).
function ldate(string $d, bool $year = false): string
{
    $ts = strtotime($d);
    return t(date('D', $ts)) . ' ' . date('j', $ts) . ' ' . t(date('M', $ts)) . ($year ? ' ' . date('Y', $ts) : '');
}
