<?php
declare(strict_types=1);

const DEPOSIT_TYPES = ['none' => 'No deposit (pay at property)', 'percent' => 'Percentage deposit', 'full' => 'Full payment upfront'];
const BILLING_TYPES = ['monthly' => 'Monthly fee', 'commission' => 'Commission per booking', 'hybrid' => 'Monthly fee + commission'];

const PROPERTY_GROUPS = [
    'basics' => ['name', 'slug', 'code', 'type', 'status', 'plan_id'],
    'contact' => ['email', 'phone', 'whatsapp', 'address', 'city', 'district', 'country', 'latitude', 'longitude', 'description'],
    'stay' => ['check_in_time', 'check_out_time', 'currency', 'timezone'],
    'policies' => ['vat_percent', 'service_charge_percent', 'deposit_type', 'deposit_percent', 'auto_confirm_pay_at_property', 'approval_hours', 'guest_cancel_days', 'cancellation_policy', 'terms', 'report_noshow_revenue', 'report_exclude_owner_blocks', 'infant_max_age', 'child_max_age', 'infants_count_occupancy', 'allow_deal_stacking'],
    'branding' => ['primary_color', 'secondary_color'],
];

function property_defs(): array
{
    $plans = ['' => 'No plan yet'];
    foreach (rows('SELECT id, name, is_active FROM plans ORDER BY name') as $p) $plans[(string)$p['id']] = $p['name'] . ($p['is_active'] ? '' : ' (inactive)');
    return [
        'name' => ['label' => 'Property name', 'required' => true, 'maxlen' => 150],
        'slug' => ['label' => 'Slug', 'type' => 'slug', 'required' => true, 'maxlen' => 60, 'help' => 'Booking page: ' . app_url('/') . '<slug>'],
        'code' => ['label' => 'Booking code', 'maxlen' => 4, 'placeholder' => 'SHV', 'help' => '3–4 letters at the start of booking references, e.g. SHV-2612-K7QM.'],
        'type' => ['label' => 'Type', 'type' => 'select', 'options' => PROPERTY_TYPES, 'required' => true],
        'status' => ['label' => 'Status', 'type' => 'select', 'options' => PROPERTY_STATUSES, 'required' => true, 'help' => 'Only active properties have a public booking page.'],
        'plan_id' => ['label' => 'Plan', 'type' => 'select', 'options' => $plans],
        'email' => ['label' => 'Reservations email', 'type' => 'email', 'maxlen' => 190],
        'phone' => ['label' => 'Phone', 'type' => 'tel'],
        'whatsapp' => ['label' => 'WhatsApp', 'type' => 'tel'],
        'address' => ['label' => 'Address', 'maxlen' => 255],
        'city' => ['label' => 'City / town', 'maxlen' => 100],
        'district' => ['label' => 'District', 'maxlen' => 100],
        'country' => ['label' => 'Country', 'maxlen' => 100, 'required' => true, 'default' => 'Sri Lanka'],
        'latitude' => ['label' => 'Latitude', 'type' => 'decimal', 'min' => -90, 'max' => 90, 'scale' => 7],
        'longitude' => ['label' => 'Longitude', 'type' => 'decimal', 'min' => -180, 'max' => 180, 'scale' => 7],
        'description' => ['label' => 'Description', 'type' => 'textarea', 'maxlen' => 5000, 'rows' => 5],
        'check_in_time' => ['label' => 'Check-in from', 'type' => 'time', 'required' => true],
        'check_out_time' => ['label' => 'Check-out by', 'type' => 'time', 'required' => true],
        'currency' => ['label' => 'Currency', 'type' => 'currency', 'required' => true],
        'timezone' => ['label' => 'Timezone', 'type' => 'timezone', 'required' => true],
        'vat_percent' => ['label' => 'VAT %', 'type' => 'decimal', 'min' => 0, 'max' => 100, 'required' => true],
        'service_charge_percent' => ['label' => 'Service charge %', 'type' => 'decimal', 'min' => 0, 'max' => 100, 'required' => true],
        'deposit_type' => ['label' => 'Payment at booking', 'type' => 'select', 'options' => DEPOSIT_TYPES, 'required' => true],
        'deposit_percent' => ['label' => 'Deposit %', 'type' => 'decimal', 'min' => 1, 'max' => 100, 'help' => 'Only used for a percentage deposit.'],
        'auto_confirm_pay_at_property' => ['label' => 'Confirm "pay at property" bookings automatically', 'type' => 'checkbox', 'help' => 'Off: you approve each one in Bookings.'],
        'approval_hours' => ['label' => 'Hours you have to approve a request', 'type' => 'int', 'min' => 1, 'max' => 168, 'default' => 24, 'help' => 'After this an unanswered request ends and its dates are free again. You get a reminder half way. Empty = 24.'],
        'guest_cancel_days' => ['label' => 'Guests can cancel online until (days before check-in)', 'type' => 'int', 'min' => 0, 'max' => 365, 'help' => 'Leave empty if guests must contact you to cancel.'],
        'report_noshow_revenue' => ['label' => 'No-shows in reports', 'type' => 'select', 'options' => ['paid' => 'Count only what the guest paid', 'total' => 'Count the full booking value', 'none' => 'Leave them out'], 'default' => 'paid'],
        'report_exclude_owner_blocks' => ['label' => 'Owner blocks reduce available room nights in reports', 'type' => 'checkbox', 'help' => 'Off: blocked nights still count as available (only maintenance is removed).'],
        'infant_max_age' => ['label' => 'Infants are aged up to', 'type' => 'int', 'min' => 0, 'max' => 5, 'default' => 5, 'help' => 'Infants stay free.'],
        'child_max_age' => ['label' => 'Children are aged up to', 'type' => 'int', 'min' => 1, 'max' => 17, 'default' => 11, 'help' => 'Older children are charged as adults.'],
        'infants_count_occupancy' => ['label' => 'Infants count toward room occupancy', 'type' => 'checkbox'],
        'allow_deal_stacking' => ['label' => 'Let a promo code combine with automatic deals', 'type' => 'checkbox', 'help' => 'Off: the guest gets the single best discount.'],
        'cancellation_policy' => ['label' => 'Cancellation policy', 'type' => 'textarea', 'maxlen' => 5000, 'rows' => 5],
        'terms' => ['label' => 'Terms & conditions', 'type' => 'textarea', 'maxlen' => 20000, 'rows' => 6],
        'primary_color' => ['label' => 'Primary colour', 'type' => 'color', 'help' => 'Used for the dashboard header and buttons.'],
        'secondary_color' => ['label' => 'Secondary colour', 'type' => 'color', 'default_display' => '#D4F26A'],
    ];
}

// Validates a set of property fields, including rules that span fields. $id = property being edited.
function validate_property(array $names, array $in, ?int $id = null): array
{
    [$data, $errors] = validate_fields(property_defs(), $names, $in);
    if (array_key_exists('slug', $data) && !isset($errors['slug']) && $data['slug']) {
        if (val('SELECT id FROM properties WHERE slug = ? AND id <> ?', [$data['slug'], $id ?? 0])) $errors['slug'] = 'Another property already uses this slug.';
    }
    if (array_key_exists('code', $data) && !isset($errors['code'])) {
        $data['code'] = $data['code'] ? strtoupper($data['code']) : null;
        if ($data['code'] !== null && !preg_match('/^[A-Z]{3,4}$/', $data['code'])) $errors['code'] = 'Use 3 or 4 letters, like SHV.';
        elseif ($data['code'] !== null && val('SELECT id FROM properties WHERE code = ? AND id <> ?', [$data['code'], $id ?? 0])) $errors['code'] = 'Another property already uses this code.';
    }
    if (array_key_exists('plan_id', $data)) $data['plan_id'] = $data['plan_id'] ? (int)$data['plan_id'] : null;
    if (array_key_exists('deposit_type', $data)) {
        if ($data['deposit_type'] === 'percent') {
            if (empty($data['deposit_percent']) && !isset($errors['deposit_percent'])) $errors['deposit_percent'] = 'Enter the deposit percentage.';
        } else {
            $data['deposit_percent'] = null;
        }
    }
    if (array_key_exists('latitude', $data) && array_key_exists('longitude', $data)
        && ($data['latitude'] === null) !== ($data['longitude'] === null)) {
        $errors['longitude'] = 'Enter both latitude and longitude, or neither.';
    }
    return [$data, $errors];
}

function property_defaults(): array
{
    return ['type' => 'villa', 'status' => 'draft', 'country' => 'Sri Lanka', 'check_in_time' => '14:00:00', 'check_out_time' => '11:00:00',
        'currency' => 'LKR', 'timezone' => 'Asia/Colombo', 'vat_percent' => '0.00', 'service_charge_percent' => '0.00', 'deposit_type' => 'full'];
}

function deposit_summary(array $p): string
{
    return match ($p['deposit_type']) {
        'none' => 'No deposit',
        'percent' => pct($p['deposit_percent']) . ' deposit',
        default => 'Full payment upfront',
    };
}

function plan_summary(array $plan): string
{
    return match ($plan['billing_type']) {
        'monthly' => money($plan['monthly_fee_lkr']) . ' / month',
        'commission' => pct($plan['commission_percent']) . ' per booking',
        default => money($plan['monthly_fee_lkr']) . ' / month + ' . pct($plan['commission_percent']),
    };
}

function logo_url(array $p): ?string { return $p['logo_path'] ? '/media/logo/' . (int)$p['id'] . '?v=' . substr(md5((string)$p['logo_path']), 0, 8) : null; }
