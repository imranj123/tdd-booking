<?php
declare(strict_types=1);

// The public demo: one made-up property with a view-only login (/demo) that is put back every night.
// is_demo = 1 means: no online payments, no emails, not in search engines, not in platform totals, no statements.
// Only properties with is_demo = 1 can ever be reset.
const DEMO_SLUG = 'demo-villa';
const DEMO_EMAIL = 'demo@isthoppu.invalid';

function demo_property(): ?array { return row('SELECT * FROM properties WHERE is_demo = 1 ORDER BY id LIMIT 1'); }
function demo_user(): ?array { return row('SELECT * FROM users WHERE is_demo = 1 AND is_super_admin = 0 ORDER BY id LIMIT 1'); }
function demo_is_open(): bool { return platform_setting('demo_open', '0') === '1' && demo_property() && demo_user(); }

// Nobody but a super admin may change anything in the demo.
function demo_read_only(): bool
{
    $u = current_user();
    return $u && !$u['is_super_admin'] && (!empty($u['is_demo']) || !empty(current_property()['is_demo']));
}

// Safe to repeat: returns the existing demo if there is one.
function create_demo_property(): array
{
    if ($p = demo_property()) return $p;
    if (val('SELECT id FROM properties WHERE slug = ?', [DEMO_SLUG])) throw new RuntimeException('A property already uses the address "' . DEMO_SLUG . '".');
    if (val('SELECT id FROM users WHERE email = ? AND is_super_admin = 1', [DEMO_EMAIL])) throw new RuntimeException('The demo login can\'t be a super admin.');
    $free = array_filter(['DMO', 'DMV', 'XDM', 'DEMO'], fn($c) => !val('SELECT id FROM properties WHERE code = ?', [$c]));
    if (!$free) throw new RuntimeException('No free booking code for the demo.');
    seed_demo_property(DEMO_EMAIL, ['name' => BRAND . ' Demo Villa', 'slug' => DEMO_SLUG, 'code' => reset($free), 'email' => DEMO_EMAIL, 'phone' => '+94 70 000 0000', 'whatsapp' => null,
        'description' => 'A made-up hillside villa above Ella, for trying out ' . BRAND . '. Nothing here can be booked for real.', 'is_demo' => 1, 'auto_confirm_pay_at_property' => 1]);
    $p = demo_property();
    // No password: the only way in is the /demo button.
    q("UPDATE users SET is_demo = 1, password_hash = NULL, name = 'Demo Visitor' WHERE email = ?", [DEMO_EMAIL]);
    insert('property_payment_gateways', ['property_id' => $p['id'], 'provider' => 'pay_at_property', 'config' => '{}', 'mode' => 'live', 'is_enabled' => 1, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    reset_demo_property((int)$p['id']);
    return $p;
}

// Nightly.
function reset_demo_properties(): int
{
    $n = 0;
    foreach (rows('SELECT id FROM properties WHERE is_demo = 1') as $p) { reset_demo_property((int)$p['id']); $n++; }
    return $n;
}

// Removes every booking of the demo and makes fresh sample ones around today. Refuses any other property.
function reset_demo_property(int $pid): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $p = row('SELECT * FROM properties WHERE id = ? AND is_demo = 1 FOR UPDATE', [$pid]);
        if (!$p) throw new LogicException('Only a demo property can be reset.');
        q('UPDATE external_events SET booking_id = NULL WHERE property_id = ?', [$pid]);
        q('DELETE FROM payments WHERE property_id = ? AND refund_of_id IS NOT NULL', [$pid]);
        foreach (['payments', 'availability_blocks', 'booking_rooms', 'email_log', 'ical_conflicts', 'bookings', 'stats_daily'] as $t) q("DELETE FROM `$t` WHERE property_id = ?", [$pid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    // The samples go through the normal booking code, so prices and dates are right. Their log entries would only be noise.
    $GLOBALS['__quiet_log'] = true;
    try { demo_bookings($p); } finally { unset($GLOBALS['__quiet_log']); }
    log_activity('demo.reset', ['property_id' => $pid]);
}

function demo_bookings(array $p): void
{
    $pid = (int)$p['id'];
    $types = array_column(rows('SELECT id, slug FROM room_types WHERE property_id = ?', [$pid]), 'id', 'slug');
    $today = property_today($p);
    // [room, first night counted from today, nights, guest, country, state, source, share paid in percent]
    $list = [
        ['garden-room', -20, 3, 'Nimal Fernando', 'Sri Lanka', 'checked_out', 'website', 100],
        ['hill-view-suite', -14, 4, 'Anna Keller', 'Germany', 'checked_out', 'website', 100],
        ['garden-room', -9, 2, 'Ruwan Silva', 'Sri Lanka', 'checked_out', 'manual', 100],
        ['hill-view-suite', -6, 3, 'Tom Baker', 'United Kingdom', 'cancelled', 'website', 0],
        ['hill-view-suite', -2, 4, 'Claire Martin', 'France', 'checked_in', 'website', 30],
        ['garden-room', -1, 3, 'Dilani Perera', 'Sri Lanka', 'checked_in', 'manual', 100],
        ['garden-room', 0, 2, 'Lucas Meyer', 'Switzerland', 'confirmed', 'website', 30],
        ['garden-room', 2, 3, 'Priya Raman', 'India', 'confirmed', 'website', 30],
        ['hill-view-suite', 3, 3, 'James Wilson', 'Australia', 'confirmed', 'website', 100],
        ['garden-room', 6, 4, 'Kasun Jayasuriya', 'Sri Lanka', 'request', 'website', 0],
        ['hill-view-suite', 9, 2, 'Sofia Rossi', 'Italy', 'confirmed', 'website', 30],
        ['garden-room', 14, 5, 'Emma Clark', 'United Kingdom', 'confirmed', 'website', 30],
        ['hill-view-suite', 20, 3, 'Daniel Novak', 'Austria', 'confirmed', 'manual', 0],
        ['entire-villa', 35, 3, 'Fathima Nazeer', 'Sri Lanka', 'confirmed', 'website', 30],
    ];
    foreach ($list as $i => [$slug, $from, $nights, $name, $country, $state, $source, $share]) {
        if (!isset($types[$slug])) continue;
        $in = add_days($today, $from);
        $out = add_days($in, $nights);
        $search = ['check_in' => $in, 'check_out' => $out, 'nights' => $nights, 'adults' => $slug === 'entire-villa' ? 6 : 2, 'children' => 0, 'infants' => 0, 'infants_in_children' => 0, 'ages' => null, 'query' => []];
        $b = create_hold($p, $search, [(int)$types[$slug] => 1], demo_guest($name, $country), $source, ['enforce_lead' => false]);
        if ($state === 'request') choose_manual_payment($b, 'bank_transfer');
        else {
            confirm_booking($b, ['method' => 'pay_at_property']);
            if ($share > 0) record_payment(reload_booking($b), from_cents((int)round(to_cents($b['total']) * $share / 100)), 'cash', null, null);
            if ($state === 'cancelled') cancel_booking(reload_booking($b), 'guest', 'Change of plans');
        }
        $made = date('Y-m-d H:i:s', min(time() - ($i % 5 + 1) * 7200, strtotime($in . ' 10:00:00') - 9 * 86400));
        $data = ['created_at' => $made] + ($state === 'request' ? [] : ['confirmed_at' => $made]);
        if ($state === 'checked_in' || $state === 'checked_out') $data += ['status' => $state, 'checked_in_at' => $in . ' 14:30:00'];
        if ($state === 'checked_out') $data += ['checked_out_at' => $out . ' 10:30:00'];
        update_where('bookings', $data, 'id = ? AND property_id = ?', [$b['id'], $pid]);
    }
    $unit = (int)val('SELECT id FROM units WHERE property_id = ? AND room_type_id = ? ORDER BY id DESC LIMIT 1', [$pid, $types['garden-room'] ?? 0]);
    if ($unit) block_dates($pid, [$unit], add_days($today, 25), add_days($today, 27), 'maintenance', 'Painting');
    stats_rebuild($pid, add_days($today, -60), add_days($today, 400));
}

// Demo bookings never keep a real person's details, because other visitors can see them.
function demo_guest(string $name = 'Demo Guest', string $country = 'Sri Lanka'): array
{
    return ['name' => $name, 'email' => 'guest-' . random_token(4) . '@isthoppu.invalid', 'phone' => '+94 70 000 0000', 'country' => $country, 'special_requests' => null];
}
