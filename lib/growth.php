<?php
declare(strict_types=1);

/* Phase 8: guest growth extras. Each part sits behind its own feature flag. */

/** The Settings → Reviews & offers tab shows when any Phase 8 setting on it is switched on for the property. */
function growth_settings_on(int $pid): bool
{
    foreach (GROWTH_SETTING_FEATURES as $f) if (feature_on($f, $pid)) return true;
    return false;
}

const GROWTH_SETTING_FEATURES = ['review_requests', 'direct_perks'];

/* ======================= Review requests (feature review_requests) ======================= */

/** True when this property asks guests for reviews: feature on and a review link saved. */
function review_ready(array $p): bool
{
    return feature_on('review_requests', (int)$p['id']) && valid_review_url((string)($p['review_url'] ?? ''));
}

/** Only https links, so a review button can never run script or point at a local address. */
function valid_review_url(string $u): bool
{
    if ($u === '' || strlen($u) > 255 || !filter_var($u, FILTER_VALIDATE_URL)) return false;
    $parts = parse_url($u);
    return ($parts['scheme'] ?? '') === 'https' && !empty($parts['host']) && str_contains($parts['host'], '.');
}

/** A booking can be asked for a review once the guest has checked out (or the stay has ended). Never test or OTA bookings. */
function review_can_ask(array $p, array $b): bool
{
    if (!review_ready($p) || $b['is_test'] || $b['source'] === 'ota') return false;
    if ($b['status'] === 'checked_out') return true;
    return in_array($b['status'], ['confirmed', 'checked_in'], true) && $b['check_out'] <= property_today($p);
}

/** Our own link (counts the click, then sends the guest to the review site). */
function review_link(array $p, array $b): string { return guest_url($p, '/thanks/' . $b['manage_token']); }

/** Records the first click and returns where to send the guest, or null. */
function review_click(array $p, array $b): ?string
{
    if (!review_can_ask($p, $b)) return null;
    q('UPDATE bookings SET review_clicked_at = ? WHERE id = ? AND property_id = ? AND review_clicked_at IS NULL', [now(), $b['id'], $p['id']]);
    return (string)$p['review_url'];
}

/** [asked, clicked] for the last 90 days: stays that ended, and how many guests opened the review link. */
function review_stats(int $pid): array
{
    $since = date('Y-m-d', strtotime('-90 days'));
    $r = row("SELECT COUNT(*) AS asked, SUM(review_clicked_at IS NOT NULL) AS clicked FROM bookings WHERE property_id = ? AND is_test = 0 AND source <> 'ota'
        AND status IN ('confirmed', 'checked_in', 'checked_out') AND check_out >= ? AND check_out <= ?", [$pid, $since, date('Y-m-d')]);
    return [(int)($r['asked'] ?? 0), (int)($r['clicked'] ?? 0)];
}

/* ======================= Settings → Reviews & offers ======================= */

/** The property fields on the Reviews & offers tab, only for features that are on. */
function growth_setting_fields(int $pid): array
{
    $f = [];
    if (feature_on('review_requests', $pid)) {
        $f['review_url'] = ['label' => 'Review link', 'maxlen' => 255, 'placeholder' => 'https://g.page/r/…/review',
            'help' => 'Google: Google Business Profile → "Ask for reviews" → copy the link. TripAdvisor or another site works too. Must start with https://.'];
    }
    if (feature_on('direct_perks', $pid)) {
        $f['direct_badge'] = ['label' => 'Badge text', 'maxlen' => 60, 'placeholder' => 'Book direct · best rate', 'help' => 'Shown at the top of your booking page. Leave empty for "Book direct · best rate" in the guest\'s language. Only promise a better price if it is true.'];
        $f['direct_perks'] = ['label' => 'Reasons to book direct', 'type' => 'textarea', 'rows' => 4, 'maxlen' => 400, 'placeholder' => "Free breakfast\nLate check-out when available\nNo booking fees", 'help' => 'One per line, up to four. Shown as written.'];
    }
    return $f;
}

function validate_growth_settings(array $v, array $fields): array
{
    $e = [];
    if (isset($fields['review_url']) && $v['review_url'] !== '' && !valid_review_url($v['review_url'])) $e['review_url'] = 'Paste the full link, starting with https://.';
    if (isset($fields['direct_perks']) && count(direct_perk_lines($v['direct_perks'])) > 4) $e['direct_perks'] = 'Up to four lines.';
    if (isset($fields['direct_perks']) && max(array_map('mb_strlen', direct_perk_lines($v['direct_perks']) ?: [''])) > 80) $e['direct_perks'] = 'Keep each line under 80 characters.';
    return $e;
}

/* ======================= "Best price here" badge (feature direct_perks) ======================= */

function direct_perk_lines(?string $text): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$text)), fn($x) => $x !== ''));
}

/** [badge text or null for the default, perks] when the feature is on; null when off. */
function direct_perks(array $p): ?array
{
    if (!feature_on('direct_perks', (int)$p['id'])) return null;
    return [trim((string)($p['direct_badge'] ?? '')) ?: null, array_slice(direct_perk_lines($p['direct_perks'] ?? ''), 0, 4)];
}

/* ======================= Returning-guest offers (feature returning_guests) ======================= */

/** Promotion kinds an owner can pick; "Returning guest" only while the feature is on (saved ones keep working only while it is on). */
function promo_kinds_for(int $pid): array
{
    $k = PROMO_KINDS;
    if (!feature_on('returning_guests', $pid)) unset($k['returning']);
    return $k;
}

/** True when this email had a real stay at this property that has ended before $today. Bookings at other properties never count. */
function is_returning_guest(int $pid, string $email, string $today): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !feature_on('returning_guests', $pid)) return false;
    return (bool)val("SELECT 1 FROM bookings WHERE property_id = ? AND guest_email = ? AND is_test = 0 AND source <> 'ota'
        AND status IN ('checked_out', 'confirmed', 'checked_in') AND check_out <= ? LIMIT 1", [$pid, $email, $today]);
}

/* ======================= Price suggestions (feature price_suggestions) ======================= */

const SUGGEST_WEEKS = 8;
const SUGGEST_HIGH = 0.8;   // this full or more, close to the date → suggest raising
const SUGGEST_LOW = 0.25;   // this empty, close to the date → suggest a lower price or last-minute deal

/**
 * Suggestions only: nothing here changes a rate. For each active room type (not whole-property types), the next SUGGEST_WEEKS
 * weeks from $today: nights taken (bookings, live holds, OTA blocks) out of nights that can be sold (owner blocks and maintenance
 * left out). Returns rows [room_type, from, to, sold, sellable, occupancy, avg_rate, action (raise|lower|null), suggested_rate].
 */
function price_suggestions(array $p, string $today): array
{
    $pid = (int)$p['id'];
    $out = [];
    $to = add_days($today, SUGGEST_WEEKS * 7);
    foreach (rows('SELECT * FROM room_types WHERE property_id = ? AND is_active = 1 AND includes_all_rooms = 0 ORDER BY sort_order, id', [$pid]) as $rt) {
        $units = (int)val("SELECT COUNT(*) FROM units WHERE property_id = ? AND room_type_id = ? AND status = 'active'", [$pid, $rt['id']]);
        if ($units === 0) continue;
        $taken = [];
        $closed = [];
        foreach (rows("SELECT ab.date, ab.reason, ab.hold_expires_at FROM availability_blocks ab JOIN units u ON u.property_id = ab.property_id AND u.id = ab.unit_id
            WHERE ab.property_id = ? AND u.room_type_id = ? AND u.status = 'active' AND ab.date >= ? AND ab.date < ?", [$pid, $rt['id'], $today, $to]) as $r) {
            if (in_array($r['reason'], ['owner_block', 'maintenance'], true)) $closed[$r['date']] = ($closed[$r['date']] ?? 0) + 1;
            elseif ($r['reason'] !== 'booking_hold' || ($r['hold_expires_at'] && $r['hold_expires_at'] > now())) $taken[$r['date']] = ($taken[$r['date']] ?? 0) + 1;
        }
        $plan = rate_plan($p, $rt, $today, $to);
        for ($w = 0; $w < SUGGEST_WEEKS; $w++) {
            $from = add_days($today, $w * 7);
            $sold = $sellable = 0;
            $rates = [];
            foreach (date_range($from, add_days($from, 7)) as $d) {
                $sold += $taken[$d] ?? 0;
                $sellable += max(0, $units - ($closed[$d] ?? 0));
                $rates[] = to_cents($plan[$d]['rate']);
            }
            if ($sellable === 0) continue;
            $occ = min(1, $sold / $sellable);
            $avg = (int)round(array_sum($rates) / count($rates));
            $action = null;
            if ($occ >= SUGGEST_HIGH && $w < 4) $action = 'raise';
            elseif ($occ <= SUGGEST_LOW && $w < 2) $action = 'lower';
            $sug = $action === 'raise' ? (int)round($avg * 1.1) : ($action === 'lower' ? (int)round($avg * 0.9) : null);
            $out[] = ['room_type' => $rt, 'from' => $from, 'to' => add_days($from, 6), 'sold' => $sold, 'sellable' => $sellable, 'occupancy' => $occ,
                'avg_rate' => from_cents($avg), 'action' => $action, 'suggested_rate' => $sug === null ? null : from_cents($sug)];
        }
    }
    return $out;
}

/* ======================= Experiences and transfers (feature experiences) ======================= */

// The guest pays the property, as for any add-on; the property settles with its supplier itself. Isthoppu never pays suppliers.
const ADDON_CATEGORIES = ['extra' => 'Extras', 'experience' => 'Experiences', 'transfer' => 'Transfers'];

function experience_defs(): array
{
    return [
        'category' => ['label' => 'Show under', 'type' => 'select', 'options' => ADDON_CATEGORIES, 'required' => true],
        'supplier_name' => ['label' => 'Supplier (only your team sees this)', 'maxlen' => 120, 'placeholder' => 'Kandy Tours, driver Nimal…'],
        'supplier_phone' => ['label' => 'Supplier phone', 'type' => 'tel', 'maxlen' => 40],
        'supplier_email' => ['label' => 'Supplier email', 'type' => 'email', 'maxlen' => 190],
    ];
}

/** Groups offerable add-ons by category in ADDON_CATEGORIES order: [category => [addons]]. */
function addons_by_category(array $addons): array
{
    $out = [];
    foreach (array_keys(ADDON_CATEGORIES) as $c) foreach ($addons as $a) if (($a['category'] ?? 'extra') === $c) $out[$c][] = $a;
    foreach ($addons as $a) if (!isset(ADDON_CATEGORIES[$a['category'] ?? 'extra'])) $out['extra'][] = $a;
    return $out;
}

/** A mailto link that lets staff send one booked add-on to its supplier from their own email. No guest contact details are included. */
function supplier_mailto(array $line, array $addon, array $p): ?string
{
    if (!filter_var((string)$addon['supplier_email'], FILTER_VALIDATE_EMAIL)) return null;
    $d = $line['service_date'] ?: $line['check_in'];
    $info = $line['info'] ? (json_decode($line['info'], true) ?: []) : [];
    $body = "Booking from {$p['name']}\n\n{$line['name']}" . ((int)$line['quantity'] > 1 ? ' × ' . (int)$line['quantity'] : '') . "\nDate: " . date('D j M Y', strtotime($d))
        . "\nReference: {$line['reference']}\nGuests: " . ((int)$line['adults'] + (int)$line['children']);
    foreach ($info as $k => $v) if ((string)$v !== '') $body .= "\n$k: $v";
    return 'mailto:' . rawurlencode($addon['supplier_email']) . '?subject=' . rawurlencode($line['name'] . ' · ' . date('j M', strtotime($d)) . ' · ' . $line['reference']) . '&body=' . rawurlencode($body);
}

/* ======================= Bank transfer slips (feature payment_slips) ======================= */

// A slip is the guest's word that they paid. Nothing is counted until staff check their own bank account and accept it,
// which records the payment with record_payment(). The money goes straight to the property's account; Isthoppu never sees it.
const SLIP_MAX_BYTES = 5 * 1024 * 1024;
const SLIP_MAX_PER_BOOKING = 5;
const SLIP_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
const SLIP_STATUSES = ['new' => 'To check', 'accepted' => 'Accepted', 'rejected' => 'Not accepted'];

/** True when the guest may upload a slip for this booking now. */
function slip_upload_open(array $p, array $b): bool
{
    return feature_on('payment_slips', (int)$p['id']) && $b['payment_method'] === 'bank_transfer' && !$b['is_test'] && $b['source'] !== 'ota'
        && (($b['status'] === 'pending' && $b['awaiting_approval']) || in_array($b['status'], ['confirmed', 'checked_in'], true))
        && to_cents($b['total']) > to_cents($b['amount_paid'])
        && (int)val('SELECT COUNT(*) FROM payment_slips WHERE property_id = ? AND booking_id = ?', [$p['id'], $b['id']]) < SLIP_MAX_PER_BOOKING;
}

/** The real type from the file's bytes (never the name or the browser's word), or null. */
function slip_type(string $tmp): ?string
{
    $head = (string)@file_get_contents($tmp, false, null, 0, 8);
    if (str_starts_with($head, '%PDF-')) return 'application/pdf';
    $info = @getimagesize($tmp);
    return $info && isset(SLIP_TYPES[$info['mime']]) ? $info['mime'] : null;
}

/** Saves an uploaded slip. Returns [slip id, null] or [null, error for the guest]. */
function store_payment_slip(array $p, array $b, array $file, ?string $amount, ?string $note): array
{
    if (!slip_upload_open($p, $b)) return [null, 'Slips can\'t be added to this booking.'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, 'Choose a photo or PDF of your slip.'];
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > SLIP_MAX_BYTES) return [null, 'The file didn\'t upload. Use a photo or PDF under 5 MB.'];
    if (!is_uploaded_file($file['tmp_name']) && app_env() !== 'testing') return [null, 'The file didn\'t upload. Use a photo or PDF under 5 MB.'];
    $type = slip_type($file['tmp_name']);
    if (!$type) return [null, 'Use a JPG, PNG, WebP photo or a PDF.'];
    $amount = trim((string)$amount);
    if ($amount !== '' && (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount) || to_cents($amount) <= 0)) return [null, 'Enter the amount you sent, or leave it empty.'];
    $dir = storage_path('slips/p' . (int)$p['id']);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Cannot create slip folder.');
    $rel = 'slips/p' . (int)$p['id'] . '/' . random_token(16) . '.' . SLIP_TYPES[$type];
    if (!copy($file['tmp_name'], storage_path() . '/' . $rel)) throw new RuntimeException('Cannot save slip.');
    $id = insert('payment_slips', ['property_id' => $p['id'], 'booking_id' => $b['id'], 'path' => $rel, 'mime' => $type, 'size_bytes' => (int)$file['size'],
        'amount' => $amount !== '' ? from_cents(to_cents($amount)) : null, 'note' => mb_substr(trim((string)$note), 0, 255) ?: null, 'status' => 'new', 'created_at' => now()]);
    log_activity('booking.slip_uploaded', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'slip' => $id]]);
    queue_owner_email($b, 'slip_uploaded');
    return [$id, null];
}

/** Staff decision. Accepting records the amount as a bank transfer payment; the slip itself proves nothing. */
function decide_payment_slip(array $b, array $slip, bool $accept, ?string $amount, int $userId): ?string
{
    if ($slip['status'] !== 'new') return 'This slip was already checked.';
    $amount = trim((string)$amount);
    if ($accept && (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount) || to_cents($amount) <= 0)) return 'Enter the amount that reached your bank account.';
    // Claim the slip first so a double click can never record the payment twice.
    $n = q("UPDATE payment_slips SET status = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ? AND property_id = ? AND booking_id = ? AND status = 'new'",
        [$accept ? 'accepted' : 'rejected', $userId, now(), $slip['id'], $b['property_id'], $b['id']])->rowCount();
    if ($n !== 1) return 'This slip was already checked.';
    if ($accept) {
        try {
            record_payment($b, from_cents(to_cents($amount)), 'bank_transfer', 'Bank slip #' . (int)$slip['id'], $userId);
        } catch (Throwable $e) {
            q("UPDATE payment_slips SET status = 'new', reviewed_by = NULL, reviewed_at = NULL WHERE id = ? AND property_id = ?", [$slip['id'], $b['property_id']]);
            throw $e;
        }
    }
    log_activity($accept ? 'booking.slip_accepted' : 'booking.slip_rejected', ['property_id' => (int)$b['property_id'], 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'slip' => (int)$slip['id']]]);
    return null;
}
