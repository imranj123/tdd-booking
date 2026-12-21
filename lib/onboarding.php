<?php
declare(strict_types=1);

// Setup guide: from invite to the first test booking. Steps are worked out from the property's own data, so they can't go out of
// date, and link to the normal screens. A draft property's team can open its booking page as a preview; bookings made there are tests.

/** Steps in order: [key => [label, help, done, href, perm, required, skip]]. */
function onboarding_steps(array $p): array
{
    $n = fn(string $sql): int => (int)val($sql, [(int)$p['id']]);
    $skipped = array_column(rows('SELECT step FROM onboarding_progress WHERE property_id = ?', [$p['id']]), 'step');
    $rooms = $n("SELECT COUNT(DISTINCT rt.id) FROM room_types rt JOIN units u ON u.room_type_id = rt.id AND u.property_id = rt.property_id WHERE rt.property_id = ? AND rt.is_active = 1 AND u.status = 'active'");
    $noRate = $n('SELECT COUNT(*) FROM room_types WHERE property_id = ? AND is_active = 1 AND (base_rate IS NULL OR base_rate <= 0)');
    $step = fn(string $label, string $help, bool $done, string $href, string $perm, bool $required = true, bool $skip = false): array => compact('label', 'help', 'done', 'href', 'perm', 'required', 'skip');
    $out = [
        'contact' => $step('Add contact details', 'Guests use this email and phone to reach you.', $p['email'] && $p['phone'], '/dashboard/settings', 'settings.edit'),
        'rooms' => $step('Add your rooms', 'A room type, and each real room of that type.', $rooms > 0, '/dashboard/rooms', 'inventory.edit'),
        'rates' => $step('Set your rates', 'Every room type needs a base rate. Seasons can come later.', $rooms > 0 && $noRate === 0, '/dashboard/rates', 'inventory.edit'),
        'policies' => $step('Set taxes, deposit and cancellation policy', 'Guests agree to these before they pay.', trim((string)$p['cancellation_policy']) !== '', '/dashboard/settings/policies', 'settings.edit'),
        'payments' => $step('Switch on a payment method', 'Guests pay straight into your own account.', (bool)checkout_gateways($p), '/dashboard/settings/payments', 'payments.edit'),
        'channels' => $step('Connect your Airbnb and Booking.com calendars', 'Blocks dates booked there. Calendars update from time to time, not instantly.',
            $n('SELECT COUNT(*) FROM calendar_connections WHERE property_id = ? AND is_active = 1 AND import_url IS NOT NULL') > 0, '/dashboard/channels', 'calendar.edit', true, true),
        'photos' => $step('Add photos', 'Shown on your booking page.', $n('SELECT COUNT(*) FROM property_photos WHERE property_id = ?') + $n('SELECT COUNT(*) FROM room_type_photos WHERE property_id = ?') > 0, '/dashboard/rooms', 'inventory.edit', false),
        'logo' => $step('Upload your logo and colours', 'Shown on your booking page.', (bool)$p['logo_path'], '/dashboard/settings/branding', 'settings.edit', false),
        'team' => $step('Invite your team', 'Front desk staff can manage bookings without seeing settings.', $n('SELECT COUNT(*) FROM property_users WHERE property_id = ?') > 1, '/dashboard/team', 'team.manage', false),
        'test' => $step('Make a test booking', 'Book a room on your own page, as a guest would. If it waits for approval, approve it under Bookings.',
            $n("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND source = 'website' AND confirmed_at IS NOT NULL") > 0, '/' . $p['slug'], 'bookings.manage'),
    ];
    // Each online gateway proves itself with one real payment on a test booking (test mode first; one small live payment before going live is fine too).
    foreach (array_keys(checkout_gateways($p)) as $g) {
        if (!empty(PAYMENT_GATEWAYS[$g]['manual'])) continue;
        $paid = (int)val("SELECT COUNT(*) FROM payments pay JOIN bookings b ON b.id = pay.booking_id AND b.property_id = pay.property_id
            WHERE pay.property_id = ? AND pay.provider = ? AND pay.status IN ('success', 'refunded') AND pay.applied = 1 AND b.is_test = 1", [$p['id'], $g]) > 0;
        $name = PAYMENT_GATEWAYS[$g]['name'] ?? $g;
        $out["pay_$g"] = $step("Test a $name payment", "Make a test booking on your page and pay with $name. Use its test mode, because live mode takes real money. Check that the booking shows as paid.",
            $paid, '/' . $p['slug'], 'bookings.manage');
    }
    foreach ($out as $k => $s) $out[$k]['skipped'] = !$s['done'] && $s['skip'] && in_array($k, $skipped, true);
    return $out;
}

// Required steps that are neither done nor answered with "not needed".
function onboarding_missing(array $steps): array
{
    return array_values(array_column(array_filter($steps, fn($s) => $s['required'] && !$s['done'] && !$s['skipped']), 'label'));
}

// "We don't need this step", or takes it back. Only for steps that allow it.
function skip_onboarding_step(array $p, string $step, bool $skip, int $userId): bool
{
    if (empty(onboarding_steps($p)[$step]['skip'])) return false;
    if ($skip) q('INSERT INTO onboarding_progress (property_id, step, updated_by, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)', [$p['id'], $step, $userId, now()]);
    else q('DELETE FROM onboarding_progress WHERE property_id = ? AND step = ?', [$p['id'], $step]);
    return true;
}

// The owner asks to go live. Returns an error or null. Asking twice sends one email.
function request_go_live(array $p): ?string
{
    if ($p['status'] !== 'draft') return 'This property is not waiting to go live.';
    if ($miss = onboarding_missing(onboarding_steps($p))) return 'Still to do: ' . implode(', ', $miss) . '.';
    if (q("UPDATE properties SET golive_requested_at = ? WHERE id = ? AND status = 'draft' AND golive_requested_at IS NULL", [now(), $p['id']])->rowCount() !== 1) return null;
    log_activity('property.golive_requested', ['property_id' => (int)$p['id'], 'entity_type' => 'property', 'entity_id' => (int)$p['id']]);
    $html = mail_layout($p['name'] . ' is ready to go live', '<p>The setup guide is finished and the property asked to go live. Check its booking page, then switch it on.</p>', 'Open property', app_url('/admin/properties/' . $p['id']));
    foreach (array_column(rows('SELECT email FROM users WHERE is_super_admin = 1'), 'email') as $to) queue_email($p, null, $to, 'golive_request', 'Ready to go live: ' . $p['name'], $html, ['from_name' => BRAND]);
    return null;
}

// Super admin switches a draft property on.
function go_live(array $p): bool
{
    if (q("UPDATE properties SET status = 'active', updated_at = ? WHERE id = ? AND status = 'draft'", [now(), $p['id']])->rowCount() !== 1) return false;
    after_going_live((int)$p['id']);
    return true;
}

// Test bookings end, so their dates are free for real guests.
function after_going_live(int $pid): void
{
    q('UPDATE properties SET golive_requested_at = NULL WHERE id = ?', [$pid]);
    $n = 0;
    foreach (rows("SELECT * FROM bookings WHERE property_id = ? AND is_test = 1 AND status IN ('pending', 'confirmed', 'checked_in', 'payment_conflict')", [$pid]) as $b) {
        release_booking($b, 'cancelled', 'system', 'Test booking');
        $n++;
    }
    log_activity('property.went_live', ['property_id' => $pid, 'entity_type' => 'property', 'entity_id' => $pid, 'meta' => ['tests_ended' => $n]]);
}

// A draft property's booking page, for its own team only. Everyone else gets "not found".
function property_preview(string $slug): ?array
{
    $u = current_user();
    $p = $u ? row("SELECT * FROM properties WHERE slug = ? AND status = 'draft'", [$slug]) : null;
    return $p && user_can_open_property($u, (int)$p['id']) && ($u['is_super_admin'] || feature_on('setup_guide', (int)$p['id'])) ? $p : null;
}
