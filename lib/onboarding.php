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
        'payments' => $step('Choose how guests pay', 'Pay at property and bank transfer work straight away. For bank transfer, add your bank details so guests know where to send the money.',
            (bool)checkout_gateways($p), '/dashboard/settings/payments', 'payments.edit'),
        'online' => $step('Take card payments online', 'PayHere or payments.lk, paid into your own account. You can add this later: guests pay at the property or by bank transfer until then.',
            (bool)array_filter(array_keys(checkout_gateways($p)), fn($g) => empty(PAYMENT_GATEWAYS[$g]['manual'])), '/dashboard/settings/payments', 'payments.edit', true, true),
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

// The step to do now: the first required one left, else the first optional one, else null.
function onboarding_next(array $steps): ?string
{
    foreach ([true, false] as $req) foreach ($steps as $k => $s) if ($s['required'] === $req && !$s['done'] && !$s['skipped']) return $k;
    return null;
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

// Why a property can't be deleted, or null when it can. Only a property that never did real business can go.
function delete_property_problem(array $p): ?string
{
    $pid = [(int)$p['id']];
    if (!empty($p['is_demo'])) return 'This is the demo. Manage it on the Demo page.';
    if ($p['status'] === 'active') return 'A live property can\'t be deleted. Suspend it instead.';
    if ($n = (int)val('SELECT COUNT(*) FROM bookings WHERE property_id = ? AND is_test = 0', $pid)) return "It has $n real booking" . ($n === 1 ? '' : 's') . '. Suspend it instead, so their history is kept.';
    if ((int)val("SELECT COUNT(*) FROM statements WHERE property_id = ? AND status IN ('issued', 'paid')", $pid)) return 'It has issued statements. Suspend it instead, so the billing history is kept.';
    return null;
}

/**
 * Deletes a property and everything that belongs to it, all or nothing. The activity log keeps its entries (they are sealed history).
 * Rows are removed table by table, retrying the ones other rows still point at. Returns an error, or null when it is gone.
 */
function delete_property(array $p, ?int $userId): ?string
{
    $pid = (int)$p['id'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $p = row('SELECT * FROM properties WHERE id = ? FOR UPDATE', [$pid]);
        if (!$p) { $pdo->rollBack(); return 'This property no longer exists.'; }
        if ($err = delete_property_problem($p)) { $pdo->rollBack(); return $err; }
        $left = array_column(rows("SELECT table_name AS t FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'property_id'
            AND table_name NOT IN ('activity_logs', 'properties')"), 't');
        for ($pass = 0; $left && $pass <= count($left); $pass++) {
            foreach ($left as $i => $t) {
                try {
                    q('DELETE FROM `' . ident($t) . '` WHERE property_id = ?', [$pid]);
                    unset($left[$i]);
                } catch (PDOException $e) {
                    if ($e->getCode() !== '23000') throw $e; // still pointed at by another table: next pass
                }
            }
        }
        if ($left) throw new RuntimeException('Could not empty: ' . implode(', ', $left));
        q('DELETE FROM properties WHERE id = ?', [$pid]);
        log_activity('property.deleted', ['property_id' => $pid, 'user_id' => $userId, 'entity_type' => 'property', 'entity_id' => $pid, 'meta' => ['name' => $p['name'], 'slug' => $p['slug']]]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    remove_dir(storage_path('photos/p' . $pid));
    return null;
}

function remove_dir(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) return;
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $f) is_dir("$dir/$f") && !is_link("$dir/$f") ? remove_dir("$dir/$f") : @unlink("$dir/$f");
    @rmdir($dir);
}

// A draft property's booking page, for its own team only. Everyone else gets "not found".
function property_preview(string $slug): ?array
{
    $u = current_user();
    $p = $u ? row("SELECT * FROM properties WHERE slug = ? AND status = 'draft'", [$slug]) : null;
    return $p && user_can_open_property($u, (int)$p['id']) && ($u['is_super_admin'] || feature_on('setup_guide', (int)$p['id'])) ? $p : null;
}
