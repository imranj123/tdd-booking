<?php
declare(strict_types=1);

/* Phase 8: guest growth extras. Each part sits behind its own feature flag. */

/** The Settings → Reviews & offers tab shows when any Phase 8 setting on it is switched on for the property. */
function growth_settings_on(int $pid): bool
{
    foreach (GROWTH_SETTING_FEATURES as $f) if (feature_on($f, $pid)) return true;
    return false;
}

const GROWTH_SETTING_FEATURES = ['review_requests', 'direct_perks', 'google_links'];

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
    if (feature_on('google_links', $pid)) {
        $f['google_listing'] = ['label' => 'Send my property to Google when it is ready', 'type' => 'checkbox'];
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

/* ======================= Gift vouchers (feature gift_vouchers) ======================= */

// The property sells a voucher and takes the money itself (cash, card machine or bank transfer). Isthoppu only keeps the code and
// its balance. Using it on a booking records a 'gift_voucher' payment on that booking. No commission applies to the sale itself.
const VOUCHER_PAID_BY = ['cash' => 'Cash', 'card' => 'Card', 'bank_transfer' => 'Bank transfer'];

function voucher_code(): string
{
    $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < 10; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)];
    return 'GV-' . substr($s, 0, 5) . '-' . substr($s, 5);
}

function normalize_voucher_code(string $c): string { return strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', trim($c))); }

/** Creates an active voucher after the property has received the money. Returns [id, errors]. */
function create_gift_voucher(array $p, array $in, ?int $userId): array
{
    $e = [];
    $amount = trim((string)($in['amount'] ?? ''));
    if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount) || to_cents($amount) <= 0) $e['amount'] = 'Enter the voucher value.';
    if (!isset(VOUCHER_PAID_BY[$in['paid_by'] ?? ''])) $e['paid_by'] = 'Choose how it was paid.';
    foreach (['buyer_email', 'recipient_email'] as $f) if (trim((string)($in[$f] ?? '')) !== '' && !filter_var(trim($in[$f]), FILTER_VALIDATE_EMAIL)) $e[$f] = 'Enter a valid email or leave it empty.';
    $exp = trim((string)($in['expires_on'] ?? ''));
    if ($exp !== '' && (!valid_date($exp) || $exp <= property_today($p))) $e['expires_on'] = 'Choose a date in the future, or leave it empty.';
    if ($e) return [null, $e];
    $s = fn(string $f, int $n) => mb_substr(trim((string)($in[$f] ?? '')), 0, $n) ?: null;
    for ($try = 0; $try < 5; $try++) {
        try {
            $id = insert('gift_vouchers', ['property_id' => $p['id'], 'code' => voucher_code(), 'amount' => from_cents(to_cents($amount)), 'balance' => from_cents(to_cents($amount)),
                'currency' => $p['currency'], 'buyer_name' => $s('buyer_name', 150), 'buyer_email' => $s('buyer_email', 190) ? mb_strtolower($s('buyer_email', 190)) : null,
                'recipient_name' => $s('recipient_name', 150), 'recipient_email' => $s('recipient_email', 190) ? mb_strtolower($s('recipient_email', 190)) : null,
                'message' => $s('message', 500), 'paid_by' => $in['paid_by'], 'status' => 'active', 'expires_on' => $exp ?: null, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            break;
        } catch (PDOException $x) {
            if ($try === 4 || !str_contains($x->getMessage(), 'uq_vouchers_code')) throw $x;
        }
    }
    log_activity('voucher.created', ['property_id' => (int)$p['id'], 'entity_type' => 'gift_voucher', 'entity_id' => $id, 'meta' => ['amount' => from_cents(to_cents($amount)), 'paid_by' => $in['paid_by']]]);
    return [$id, []];
}

/** Why a voucher can't be used now, or null. */
function voucher_problem(array $p, ?array $v): ?string
{
    if (!$v) return 'No voucher has that code.';
    if ($v['status'] !== 'active') return 'This voucher was cancelled.';
    if ($v['expires_on'] && $v['expires_on'] < property_today($p)) return 'This voucher expired on ' . nice_date($v['expires_on']) . '.';
    if (to_cents($v['balance']) <= 0) return 'This voucher has been used up.';
    return null;
}

/**
 * Uses a voucher on a booking: takes the smaller of the voucher balance, the amount asked and what is left to pay, records it as a
 * 'gift_voucher' payment and lowers the balance, all in one transaction with the voucher row locked. Returns [amount used, error].
 */
function redeem_gift_voucher(array $p, array $b, string $code, ?string $want, ?int $userId): array
{
    if ((int)$b['property_id'] !== (int)$p['id']) throw new LogicException('Booking belongs to another property.');
    if (!in_array($b['status'], ['pending', 'confirmed', 'checked_in', 'checked_out'], true) || $b['source'] === 'ota') return [null, 'Vouchers can\'t be used on this booking.'];
    if ($b['currency'] !== $p['currency']) return [null, 'This booking is in another currency.'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $v = row('SELECT * FROM gift_vouchers WHERE property_id = ? AND code = ? FOR UPDATE', [$p['id'], normalize_voucher_code($code)]);
        if ($err = voucher_problem($p, $v)) { $pdo->rollBack(); return [null, $err]; }
        $bk = row('SELECT * FROM bookings WHERE id = ? AND property_id = ? FOR UPDATE', [$b['id'], $p['id']]);
        $left = to_cents($bk['total']) - to_cents($bk['amount_paid']);
        $use = min(to_cents($v['balance']), $left);
        if ($want !== null && trim($want) !== '') {
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', trim($want)) || to_cents($want) <= 0) { $pdo->rollBack(); return [null, 'Enter a valid amount, or leave it empty to use as much as possible.']; }
            $use = min($use, to_cents($want));
        }
        if ($use <= 0) { $pdo->rollBack(); return [null, 'Nothing is left to pay on this booking.']; }
        $amt = from_cents($use);
        $payId = insert('payments', ['property_id' => $p['id'], 'booking_id' => $bk['id'], 'provider' => 'manual', 'amount' => $amt, 'currency' => $bk['currency'],
            'status' => 'success', 'method' => 'gift_voucher', 'note' => 'Gift voucher ' . $v['code'], 'recorded_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        $paid = from_cents(to_cents($bk['amount_paid']) + $use);
        update_where('bookings', ['amount_paid' => $paid, 'payment_status' => payment_status_for($paid, $bk['deposit_due'], $bk['total']), 'updated_at' => now()], 'id = ? AND property_id = ?', [$bk['id'], $p['id']]);
        update_where('gift_vouchers', ['balance' => from_cents(to_cents($v['balance']) - $use), 'updated_at' => now()], 'id = ? AND property_id = ?', [$v['id'], $p['id']]);
        insert('gift_voucher_uses', ['property_id' => $p['id'], 'voucher_id' => $v['id'], 'booking_id' => $bk['id'], 'payment_id' => $payId, 'amount' => $amt, 'used_by' => $userId, 'created_at' => now()]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    log_activity('voucher.used', ['property_id' => (int)$p['id'], 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'voucher' => (int)$v['id'], 'amount' => $amt]]);
    return [$amt, null];
}

/** Emails the voucher to the recipient (else the buyer). Returns the address used or null. */
function send_gift_voucher(array $p, array $v): ?string
{
    $to = $v['recipient_email'] ?: $v['buyer_email'];
    if (!$to) return null;
    $c1 = h($p['primary_color'] ?: '#0B4D3B');
    $html = '<div style="background:#F8F1E3;padding:24px;font-family:Arial,sans-serif;color:#1E1E1E"><div style="max-width:560px;margin:auto;background:#fff;border-radius:16px;overflow:hidden">'
        . '<div style="background:' . $c1 . ';color:#fff;padding:20px 24px;font-size:18px">' . h($p['name']) . '</div><div style="padding:24px">'
        . '<h1 style="font-size:20px;margin:0 0 12px">' . h(t('A gift voucher for you')) . '</h1>'
        . ($v['recipient_name'] ? '<p>' . h(t('Hello {name},', ['name' => $v['recipient_name']])) . '</p>' : '')
        . ($v['message'] ? '<p style="white-space:pre-line;border-left:3px solid #D9B37A;padding-left:12px">' . h($v['message']) . '</p>' : '')
        . ($v['buyer_name'] ? '<p>' . h(t('From {name}', ['name' => $v['buyer_name']])) . '</p>' : '')
        . '<p style="font-size:28px;margin:18px 0 4px">' . h(money($v['balance'], $v['currency'])) . '</p>'
        . '<p style="font-size:20px;letter-spacing:2px;margin:0 0 14px"><b>' . h($v['code']) . '</b></p>'
        . '<p>' . h(t('To use it, book at {url} and tell us the code, or give it when you contact us.', ['url' => guest_url($p, '/')])) . '</p>'
        . ($v['expires_on'] ? '<p style="color:#55524B">' . h(t('Valid until {date}.', ['date' => nice_date($v['expires_on'])])) . '</p>' : '')
        . '</div></div></div>';
    queue_email($p, null, $to, 'gift_voucher', t('Your gift voucher for {property}', ['property' => $p['name']]), $html, ['reply_to' => property_contact_email($p)]);
    log_activity('voucher.sent', ['property_id' => (int)$p['id'], 'entity_type' => 'gift_voucher', 'entity_id' => (int)$v['id'], 'meta' => []]);
    return $to;
}

/* ======================= Google free booking links (feature google_links) ======================= */

// Google shows free booking links only for prices sent by an approved connectivity partner. Isthoppu is not one yet, so this
// prepares the parts we own: the hotel list feed (/google/hotels.xml), booking links that open with the guest's dates,
// and a checklist per property. Nothing here claims a listing is live on Google.
const GOOGLE_COUNTRIES = ['sri lanka' => 'LK', 'india' => 'IN', 'maldives' => 'MV'];

/** What is still missing before a property can go in the feed: [problem, …]. */
function google_listing_gaps(array $p): array
{
    $g = [];
    if ($p['status'] !== 'active') $g[] = 'Your booking page is not live yet.';
    if (trim((string)$p['address']) === '' || trim((string)$p['city']) === '') $g[] = 'Add your street address and town (Settings → Property details).';
    if ($p['latitude'] === null || $p['longitude'] === null) $g[] = 'Add latitude and longitude (Settings → Property details).';
    if (trim((string)$p['phone']) === '') $g[] = 'Add a phone number (Settings → Property details).';
    if (!isset(GOOGLE_COUNTRIES[mb_strtolower(trim((string)$p['country']))])) $g[] = 'Your country is not supported yet.';
    if ($p['type'] === 'attraction') $g[] = 'Google hotel listings are for places to stay, not attractions.';
    return $g;
}

/** Properties in the feed: feature on, opted in, not a demo, nothing missing. */
function google_feed_properties(): array
{
    return array_values(array_filter(rows("SELECT * FROM properties WHERE google_listing = 1 AND status = 'active' AND is_demo = 0 ORDER BY id"),
        fn($p) => feature_on('google_links', (int)$p['id']) && !google_listing_gaps($p)));
}

/** Google Hotel List Feed XML (public data only: name, address, position, phone). */
function google_hotel_list_xml(): string
{
    $e = fn($v) => htmlspecialchars(trim((string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<listings xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\" xsi:noNamespaceSchemaLocation=\"http://www.gstatic.com/localfeed/local_feed.xsd\">\n  <language>en</language>\n";
    foreach (google_feed_properties() as $p) {
        $out .= "  <listing>\n    <id>isthoppu-" . (int)$p['id'] . "</id>\n    <name>" . $e($p['name']) . "</name>\n    <address format=\"simple\">\n";
        foreach (['addr1' => $p['address'], 'city' => $p['city'], 'province' => $p['district']] as $k => $v) if (trim((string)$v) !== '') $out .= "      <component name=\"$k\">" . $e($v) . "</component>\n";
        $out .= "    </address>\n    <country>" . GOOGLE_COUNTRIES[mb_strtolower(trim((string)$p['country']))] . "</country>\n"
            . "    <latitude>" . $e($p['latitude']) . "</latitude>\n    <longitude>" . $e($p['longitude']) . "</longitude>\n"
            . "    <phone type=\"main\">" . $e($p['phone']) . "</phone>\n"
            . "    <category>" . ($p['type'] === 'villa' ? 'vacation rental' : ($p['type'] === 'guesthouse' ? 'guest house' : 'hotel')) . "</category>\n  </listing>\n";
    }
    return $out . "</listings>\n";
}

/** The link Google (or anyone) can use to open the property with dates filled in. */
function google_booking_link(array $p): string
{
    return guest_url($p, '/') . '?check_in=CHECKINDATE&check_out=CHECKOUTDATE&adults=NUMADULTS&utm_source=google&utm_medium=free_booking_link';
}

/* ======================= Owner phone app (feature owner_app) ======================= */

// An installable web app for the dashboard. The service worker never stores bookings or guest data: pages always come from the
// network, and only the offline page, the stylesheet, fonts and icons are kept on the phone.
const OWNER_APP_VERSION = 1;

function owner_app_manifest(): string
{
    return json_encode([
        'name' => BRAND, 'short_name' => BRAND, 'id' => '/dashboard/today', 'start_url' => '/dashboard/today', 'scope' => '/',
        'display' => 'standalone', 'background_color' => '#F8F1E3', 'theme_color' => TDD_COLOR,
        'description' => 'Today\'s arrivals, departures and bookings for your property.',
        'icons' => [['src' => '/assets/icons/app-192.png', 'sizes' => '192x192', 'type' => 'image/png'], ['src' => '/assets/icons/app-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
            ['src' => '/assets/icons/app-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable']],
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
}

function owner_app_worker(): string
{
    $cache = 'isthoppu-app-' . OWNER_APP_VERSION;
    $keep = ['/assets/offline.html', '/assets/app.css?v=16', '/assets/fonts/poppins-400.woff2', '/assets/fonts/poppins-500.woff2', '/assets/icons/app-192.png'];
    return "'use strict';\nconst CACHE = " . json_encode($cache) . ";\nconst KEEP = " . json_encode($keep, JSON_UNESCAPED_SLASHES) . ";\n" . <<<'JS'
self.addEventListener('install', (e) => { e.waitUntil(caches.open(CACHE).then((c) => c.addAll(KEEP)).then(() => self.skipWaiting())); });
self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});
// Pages: always the network (bookings are never stored on the phone); the offline page only when there is no connection.
self.addEventListener('fetch', (e) => {
  const r = e.request;
  if (r.method !== 'GET' || new URL(r.url).origin !== location.origin) return;
  if (r.mode === 'navigate') { e.respondWith(fetch(r).catch(() => caches.match('/assets/offline.html'))); return; }
  const path = new URL(r.url).pathname + new URL(r.url).search;
  if (KEEP.includes(path)) e.respondWith(caches.match(path).then((hit) => hit || fetch(r)));
});
JS;
}

/** Everything for the Today screen, for one property and one day. Front desk sees no money. */
function owner_today(array $p, string $today): array
{
    $pid = (int)$p['id'];
    $live = "status IN ('confirmed', 'checked_in', 'checked_out') AND is_test = 0";
    return [
        'arrivals' => rows("SELECT * FROM bookings WHERE property_id = ? AND check_in = ? AND status IN ('confirmed', 'checked_in') AND is_test = 0 ORDER BY status DESC, guest_name", [$pid, $today]),
        'departures' => rows("SELECT * FROM bookings WHERE property_id = ? AND check_out = ? AND status IN ('checked_in', 'confirmed', 'checked_out') AND is_test = 0 ORDER BY status, guest_name", [$pid, $today]),
        'in_house' => (int)val("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND status = 'checked_in' AND check_out > ?", [$pid, $today]),
        'waiting' => (int)val("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND status = 'pending' AND awaiting_approval = 1", [$pid]),
        'new_today' => (int)val("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND $live AND created_at >= ?", [$pid, $today . ' 00:00:00']),
        'slips' => feature_on('payment_slips', $pid) ? (int)val("SELECT COUNT(*) FROM payment_slips WHERE property_id = ? AND status = 'new'", [$pid]) : 0,
        'extras' => rows("SELECT ba.name, ba.quantity, b.reference, b.id AS bid, b.guest_name FROM booking_addons ba JOIN bookings b ON b.id = ba.booking_id AND b.property_id = ba.property_id
            WHERE ba.property_id = ? AND COALESCE(ba.service_date, b.check_in) = ? AND b.status IN ('confirmed', 'checked_in') ORDER BY ba.name", [$pid, $today]),
    ];
}

/* ======================= Booking pop-up (feature widget_popup) ======================= */

// The widget can open the booking page in a pop-up on the property's own website (an iframe).
// - Only public booking pages of a property with the feature on may be framed; everything else keeps frame-ancestors 'none'.
// - Inside the pop-up the guest gets a separate session cookie (tddembed: SameSite=None, Partitioned), never the staff session.
// - Browsers that block that cookie (e.g. Safari) get a "continue in a new tab" card inside the pop-up.
// - Payment always leaves the pop-up (target _top, after the guest clicks): gateways refuse to be framed.

/** A page being loaded inside an iframe (or the pop-up's own cookie check). */
function is_embedded_request(): bool
{
    return ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'iframe' || ($_SERVER['HTTP_X_ISTHOPPU_EMBED'] ?? '') === '1';
}

/** Called by the booking pages: may this response be shown inside the pop-up? */
function embed_allowed(array $p): bool
{
    if (!is_embedded_request() || !feature_on('widget_popup', (int)$p['id'])) return false;
    $GLOBALS['__frame_ok'] = true;
    return true;
}
