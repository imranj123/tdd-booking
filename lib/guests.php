<?php
declare(strict_types=1);

// Phase 4, guest growth: guest records, automatic guest emails, enquiries and quotes, checkout recovery.
// Each part has its own feature flag. Guest records are always kept up to date; only their screens are behind `guest_crm`.

/* ======================= Guest records ======================= */

/**
 * Links a booking to the property's guest record for its email (one record per email per property; the same person at two
 * properties is two records). Name, phone and country follow the latest booking. Returns the guest id, or null without an email.
 */
function guest_link(int $pid, int $bookingId): ?int
{
    $b = row('SELECT guest_email, guest_name, guest_phone, guest_country FROM bookings WHERE id = ? AND property_id = ?', [$bookingId, $pid]);
    $email = mb_strtolower(trim((string)($b['guest_email'] ?? '')));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;
    q('INSERT INTO guests (property_id, email, name, phone, country, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE name = VALUES(name), phone = COALESCE(NULLIF(VALUES(phone), \'\'), phone), country = COALESCE(VALUES(country), country),
        updated_at = VALUES(updated_at), id = LAST_INSERT_ID(id)', [$pid, $email, mb_substr((string)$b['guest_name'], 0, 150), mb_substr((string)$b['guest_phone'], 0, 40), $b['guest_country'], now(), now()]);
    $gid = (int)db()->lastInsertId();
    q('UPDATE bookings SET guest_id = ? WHERE id = ? AND property_id = ?', [$gid, $bookingId, $pid]);
    return $gid;
}

// Stays and spend count real stays only (not cancelled, expired or test bookings).
const GUEST_STAY_SQL = "b.status IN ('confirmed', 'checked_in', 'checked_out', 'no_show') AND b.is_test = 0";

function guest_unsub_token(array $g): string
{
    if ($g['unsub_token']) return $g['unsub_token'];
    $t = random_token(24);
    q('UPDATE guests SET unsub_token = ? WHERE id = ? AND property_id = ? AND unsub_token IS NULL', [$t, $g['id'], $g['property_id']]);
    return (string)val('SELECT unsub_token FROM guests WHERE id = ? AND property_id = ?', [$g['id'], $g['property_id']]);
}

/* ======================= Automatic guest emails ======================= */

// Default text is translated into the guest's language; text an owner writes is sent as written. Paragraphs are separate so each can be translated.
const GUEST_MESSAGE_KINDS = [
    'pre_arrival' => ['name' => 'Before arrival', 'when' => 'days before check-in', 'days' => 3, 'subject' => 'Your stay at {property} is coming up',
        'body' => ['Hello {guest_name},', 'We look forward to welcoming you on {check_in}. Check-in is from {check_in_time}. To tell us your arrival time or ask anything, just reply to this email.', 'See you soon,', '{property}']],
    'balance_due' => ['name' => 'Balance reminder', 'when' => 'days before check-in, only while something is left to pay', 'days' => 7, 'subject' => 'Payment reminder for your stay at {property}',
        'body' => ['Hello {guest_name},', '{balance} is still to pay for your booking {reference} ({check_in} to {check_out}). Please pay as agreed with us before you arrive, or reply to this email if you have any questions.', 'Thank you,', '{property}']],
    'post_stay' => ['name' => 'After the stay', 'when' => 'days after check-out', 'days' => 1, 'subject' => 'Thank you for staying at {property}',
        'body' => ['Hello {guest_name},', 'Thank you for staying with us. We hope you enjoyed it and would love to welcome you back. Reply to this email to tell us how it went.', '{property}']],
];

/** The property's settings for each kind, with defaults: [kind => [is_enabled, days, subject, body]]. All are off until the owner switches them on. */
function guest_message_settings(int $pid): array
{
    $saved = [];
    foreach (rows('SELECT * FROM guest_message_settings WHERE property_id = ?', [$pid]) as $r) $saved[$r['kind']] = $r;
    $out = [];
    foreach (GUEST_MESSAGE_KINDS as $k => $d) $out[$k] = ['is_enabled' => (int)($saved[$k]['is_enabled'] ?? 0), 'days' => (int)($saved[$k]['days'] ?? $d['days']),
        'subject' => (string)($saved[$k]['subject'] ?? ''), 'body' => (string)($saved[$k]['body'] ?? '')];
    return $out;
}

/** [subject, paragraphs] for one booking, in the guest's language unless the owner wrote their own text. */
function guest_message_text(array $p, array $b, string $kind, array $set): array
{
    $vars = ['guest_name' => $b['guest_name'], 'property' => $p['name'], 'reference' => $b['reference'], 'check_in' => ldate($b['check_in'], true),
        'check_out' => ldate($b['check_out'], true), 'check_in_time' => substr((string)$p['check_in_time'], 0, 5),
        'balance' => money(from_cents(max(0, to_cents($b['total']) - to_cents($b['amount_paid']))), $b['currency'])];
    $fill = fn(string $s) => strtr($s, array_combine(array_map(fn($k) => '{' . $k . '}', array_keys($vars)), array_map('strval', $vars)));
    $d = GUEST_MESSAGE_KINDS[$kind];
    $subject = trim($set['subject']) !== '' ? $fill($set['subject']) : t($d['subject'], $vars);
    $body = trim($set['body']) !== '' ? array_map($fill, preg_split('/\R\s*\R/', trim($set['body'])))
        : array_map(fn($x) => t($x, $vars), $d['body']);
    return [$subject, $body];
}

function guest_message_html(array $p, array $b, string $subject, array $paras, ?string $unsubscribe = null, ?string $review = null): string
{
    $c1 = h($p['primary_color'] ?: '#0E4A2F');
    $c2 = h($p['secondary_color'] ?: '#D4F26A');
    $lq = ($b['lang'] ?? 'en') !== 'en' ? '?lang=' . $b['lang'] : '';
    $body = implode('', array_map(fn($x) => '<p style="margin:0 0 14px;line-height:1.55">' . nl2br(h($x)) . '</p>', $paras));
    return '<div style="background:#F4F7F1;padding:24px;font-family:Arial,sans-serif;color:#10261a"><div style="max-width:560px;margin:auto;background:#fff;border-radius:18px;overflow:hidden">'
        . '<div style="background:' . $c1 . ';color:#fff;padding:20px 24px;font-size:18px;font-weight:800">' . h($p['name']) . '</div>'
        . '<div style="padding:24px"><h1 style="font-size:20px;margin:0 0 14px">' . h($subject) . '</h1>' . $body
        . ($review ? '<p style="margin:22px 0 0"><a href="' . h($review) . '" style="background:' . $c1 . ';color:#fff;padding:12px 22px;border-radius:10px;text-decoration:none;font-weight:700">' . h(t('Leave a review')) . '</a></p>' : '')
        . '<p style="margin:22px 0 0"><a href="' . h(guest_url($p, '/manage/' . $b['manage_token']) . $lq) . '" style="background:' . $c2 . ';color:#10261a;padding:12px 22px;border-radius:999px;text-decoration:none;font-weight:800">' . h(t('View your booking')) . '</a></p>'
        . ($unsubscribe ? '<p style="margin:22px 0 0;font-size:12px;color:#5b6b60"><a href="' . h($unsubscribe) . '" style="color:#5b6b60">' . h(t('Stop emails like this')) . '</a></p>' : '')
        . '</div></div></div>';
}

/** Bookings due for one kind of message today. Never test bookings, OTA guests (their address belongs to Airbnb or Booking.com) or bookings without email. */
function guest_messages_due(array $p, string $kind, int $days, int $limit): array
{
    $today = property_today($p);
    [$when, $args] = match ($kind) {
        'pre_arrival' => ["b.status = 'confirmed' AND b.check_in > ? AND b.check_in <= ?", [$today, add_days($today, $days)]],
        'balance_due' => ["b.status = 'confirmed' AND b.check_in > ? AND b.check_in <= ? AND b.total > b.amount_paid", [$today, add_days($today, $days)]],
        // A stay that ended more than a week before the email was switched on is left alone.
        'post_stay' => ["b.status IN ('confirmed', 'checked_in', 'checked_out') AND b.check_out <= ? AND b.check_out > ?
            AND NOT EXISTS (SELECT 1 FROM guests g WHERE g.property_id = b.property_id AND g.id = b.guest_id AND g.unsubscribed_at IS NOT NULL)", [add_days($today, -$days), add_days($today, -$days - 7)]],
    };
    return rows("SELECT b.* FROM bookings b WHERE b.property_id = ? AND $when AND b.is_test = 0 AND b.source <> 'ota' AND b.guest_email <> ''
        AND NOT EXISTS (SELECT 1 FROM guest_message_log l WHERE l.property_id = b.property_id AND l.booking_id = b.id AND l.kind = ?) ORDER BY b.id LIMIT $limit",
        [$p['id'], ...$args, $kind]);
}

/**
 * Every 5 minutes, safe to repeat: sends the guest emails each property switched on. The text is written at sending time from the booking
 * as it is now, and each booking gets each kind at most once. Returns how many were sent.
 */
function send_guest_messages(int $limit = 100): int
{
    $n = 0;
    foreach (rows("SELECT * FROM properties WHERE status = 'active' AND is_demo = 0 ORDER BY id") as $p) {
        if ($n >= $limit || !feature_on('guest_messages', (int)$p['id'])) continue;
        foreach (guest_message_settings((int)$p['id']) as $kind => $set) {
            if (!$set['is_enabled']) continue;
            foreach (guest_messages_due($p, $kind, $set['days'], $limit - $n) as $b) {
                if (q('INSERT IGNORE INTO guest_message_log (property_id, booking_id, kind, created_at) VALUES (?, ?, ?, ?)', [$p['id'], $b['id'], $kind, now()])->rowCount() !== 1) continue;
                $eid = with_lang($b['lang'] ?: 'en', function () use ($p, $b, $kind, $set) {
                    [$subject, $body] = guest_message_text($p, $b, $kind, $set);
                    $unsub = null;
                    if ($kind === 'post_stay' && ($g = row('SELECT * FROM guests WHERE id = ? AND property_id = ?', [$b['guest_id'], $p['id']]))) $unsub = guest_url($p, '/unsubscribe/' . guest_unsub_token($g));
                    $review = $kind === 'post_stay' && review_can_ask($p, $b) ? review_link($p, $b) : null;
                    return queue_email($p, $b, $b['guest_email'], 'guest_' . $kind, $subject, guest_message_html($p, $b, $subject, $body, $unsub, $review), ['reply_to' => property_contact_email($p)]);
                });
                q('UPDATE guest_message_log SET email_log_id = ? WHERE property_id = ? AND booking_id = ? AND kind = ?', [$eid ?: null, $p['id'], $b['id'], $kind]);
                $n++;
            }
        }
    }
    return $n;
}

/* ======================= Checkout recovery ======================= */

/**
 * Every 5 minutes: one email to a guest who asked for it and didn't finish, 30 minutes to a day after the rooms were released. Never when they
 * booked since, never more than one in 7 days to the same address. The link opens the search again, so price and availability are checked anew.
 */
function send_checkout_recoveries(int $limit = 50): int
{
    $n = 0;
    $list = rows("SELECT b.* FROM bookings b JOIN properties p ON p.id = b.property_id
        WHERE b.status = 'expired' AND b.recovery_consent = 1 AND b.recovery_sent_at IS NULL AND b.is_test = 0 AND p.status = 'active' AND p.is_demo = 0
            AND b.hold_expires_at <= ? AND b.hold_expires_at >= ? AND b.guest_email <> ''
            AND NOT EXISTS (SELECT 1 FROM bookings o WHERE o.property_id = b.property_id AND o.guest_email = b.guest_email AND o.id <> b.id
                AND (o.recovery_sent_at >= ? OR (o.created_at >= b.created_at AND o.status IN ('pending', 'confirmed', 'checked_in', 'checked_out', 'no_show'))))
        ORDER BY b.id LIMIT $limit", [date('Y-m-d H:i:s', time() - 1800), date('Y-m-d H:i:s', time() - 86400), date('Y-m-d H:i:s', time() - 7 * 86400)]);
    foreach ($list as $b) {
        if (!feature_on('checkout_recovery', (int)$b['property_id'])) continue;
        $p = booking_property($b);
        if ($b['check_in'] <= property_today($p)) continue;
        if (q('UPDATE bookings SET recovery_sent_at = ? WHERE id = ? AND property_id = ? AND recovery_sent_at IS NULL', [now(), $b['id'], $b['property_id']])->rowCount() !== 1) continue;
        with_lang($b['lang'] ?: 'en', function () use ($p, $b) {
            $q = ['check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'adults' => $b['adults'], 'children' => $b['children']] + (($b['lang'] ?: 'en') !== 'en' ? ['lang' => $b['lang']] : []);
            $subject = t('You didn\'t finish your booking');
            $html = guest_plain_html($p, $subject, [t('Hello {guest_name},', ['guest_name' => $b['guest_name']]),
                t('Your rooms at {property} for {check_in} to {check_out} were not booked, so they were released. If you would still like to stay, you can check prices and availability again.', ['property' => $p['name'], 'check_in' => ldate($b['check_in'], true), 'check_out' => ldate($b['check_out'], true)]),
                t('You asked us to send this once. We won\'t email you about it again.')], guest_url($p, '?' . http_build_query($q)), t('Check availability'));
            queue_email($p, $b, $b['guest_email'], 'guest_recovery', $subject . ' — ' . $p['name'], $html, ['reply_to' => property_contact_email($p)]);
        });
        $n++;
    }
    return $n;
}

function guest_plain_html(array $p, string $heading, array $paras, string $link = '', string $linkText = ''): string
{
    $c1 = h($p['primary_color'] ?: '#0E4A2F');
    $c2 = h($p['secondary_color'] ?: '#D4F26A');
    $body = implode('', array_map(fn($x) => '<p style="margin:0 0 14px;line-height:1.55">' . nl2br(h($x)) . '</p>', $paras));
    return '<div style="background:#F4F7F1;padding:24px;font-family:Arial,sans-serif;color:#10261a"><div style="max-width:560px;margin:auto;background:#fff;border-radius:18px;overflow:hidden">'
        . '<div style="background:' . $c1 . ';color:#fff;padding:20px 24px;font-size:18px;font-weight:800">' . h($p['name']) . '</div>'
        . '<div style="padding:24px"><h1 style="font-size:20px;margin:0 0 14px">' . h($heading) . '</h1>' . $body
        . ($link ? '<p style="margin:22px 0 0"><a href="' . h($link) . '" style="background:' . $c2 . ';color:#10261a;padding:12px 22px;border-radius:999px;text-decoration:none;font-weight:800">' . h($linkText) . '</a></p>' : '')
        . '</div></div></div>';
}

/* ======================= Enquiries and quotes ======================= */

const ENQUIRY_STATUSES = ['new' => 'New', 'quoted' => 'Quote sent', 'booked' => 'Booked', 'closed' => 'Closed'];
const QUOTE_STATUSES = ['sent' => 'Sent', 'accepted' => 'Accepted', 'withdrawn' => 'Withdrawn'];

/** A guest's question from the booking page. Returns [enquiry id or null, errors]. Limited per address and per email; a hidden field catches bots. */
function create_enquiry(array $p, array $in, string $ip): array
{
    $v = array_map(fn($x) => is_string($x) ? trim($x) : '', array_intersect_key($in, array_flip(['name', 'email', 'phone', 'check_in', 'check_out', 'adults', 'children', 'message', 'website'])));
    $e = [];
    if (mb_strlen($v['name'] ?? '') < 2 || mb_strlen($v['name']) > 150) $e['name'] = 'Enter your full name.';
    if (!filter_var($v['email'] ?? '', FILTER_VALIDATE_EMAIL) || mb_strlen($v['email']) > 190) $e['email'] = 'Enter a valid email address.';
    if (mb_strlen($v['phone'] ?? '') > 40) $e['phone'] = 'Enter a valid phone number.';
    $ci = $v['check_in'] ?? '';
    $co = $v['check_out'] ?? '';
    if ($ci !== '' || $co !== '') {
        if (!valid_date($ci) || $ci < property_today($p)) $e['check_in'] = 'Choose a check-in date.';
        elseif (!valid_date($co) || $co <= $ci) $e['check_out'] = 'Check-out must be after check-in.';
    }
    $adults = filter_var($v['adults'] ?? '2', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
    $children = filter_var(($v['children'] ?? '') === '' ? '0' : $v['children'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 50]]);
    if ($adults === false) $e['adults'] = 'Choose 1 to 50 adults.';
    if ($children === false) $e['children'] = 'Choose 0 to 50 children.';
    if (mb_strlen($v['message'] ?? '') < 5 || mb_strlen($v['message']) > 2000) $e['message'] = 'Write your question (up to 2000 characters).';
    if ($e) return [null, $e];
    if (($v['website'] ?? '') !== '') return [null, []]; // a bot filled the hidden field: pretend it worked
    $email = mb_strtolower($v['email']);
    $vh = visitor_hash($ip);
    if ((int)val('SELECT COUNT(*) FROM enquiries WHERE property_id = ? AND ip_hash = ? AND created_at >= ?', [$p['id'], $vh, date('Y-m-d H:i:s', time() - 3600)]) >= 3
        || (int)val('SELECT COUNT(*) FROM enquiries WHERE property_id = ? AND email = ? AND created_at >= ?', [$p['id'], $email, date('Y-m-d H:i:s', time() - 86400)]) >= 5) {
        return [null, ['message' => 'You have sent several questions already. Please wait for an answer, or contact us directly.']];
    }
    $id = insert('enquiries', ['property_id' => $p['id'], 'name' => $v['name'], 'email' => $email, 'phone' => ($v['phone'] ?? '') ?: null,
        'check_in' => $ci ?: null, 'check_out' => $co ?: null, 'adults' => (int)$adults, 'children' => (int)$children, 'message' => $v['message'],
        'status' => 'new', 'lang' => lang(), 'ip_hash' => $vh, 'created_at' => now(), 'updated_at' => now()]);
    log_activity('enquiry.received', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'enquiry', 'entity_id' => $id]);
    if ($to = property_contact_email($p)) {
        $stay = $ci ? nice_date($ci) . ' → ' . nice_date($co) . ', ' : '';
        $html = with_lang('en', fn() => mail_layout('New question from ' . $v['name'], '<p><b>' . h($stay . $adults . ' adult' . ($adults === 1 ? '' : 's') . ($children ? ', ' . $children . ' children' : '')) . '</b></p><p>'
            . nl2br(h($v['message'])) . '</p>', 'Answer or send a quote', app_url('/dashboard/enquiries/' . $id)));
        queue_email($p, null, $to, 'owner_enquiry', 'New question from ' . $v['name'], $html, ['reply_to' => $email, 'from_name' => BRAND]);
    }
    return [$id, []];
}

/** Validates the quote form. Returns [quote row to insert or null, errors]. The price is what the owner agreed; rooms are not reserved until the guest books. */
function quote_from_form(array $p, array $enq, array $in): array
{
    $e = [];
    [$search, $serr] = validate_search($p, ['check_in' => $in['check_in'] ?? '', 'check_out' => $in['check_out'] ?? '', 'adults' => $in['adults'] ?? '', 'children' => $in['children'] ?? '']);
    $e += $serr;
    $rooms = [];
    foreach ((array)($in['qty'] ?? []) as $rt => $q) if ((int)$q > 0) $rooms[(int)$rt] = (int)$q;
    if (!$rooms) $e['qty'] = 'Choose at least one room.';
    elseif (count($rooms) !== (int)val('SELECT COUNT(*) FROM room_types WHERE property_id = ? AND is_active = 1 AND id IN (' . implode(',', array_fill(0, count($rooms), '?')) . ')', [$p['id'], ...array_keys($rooms)])) $e['qty'] = 'Choose rooms from this property.';
    $total = trim((string)($in['total'] ?? ''));
    if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $total) || to_cents($total) <= 0) $e['total'] = 'Enter the total price.';
    $days = filter_var($in['valid_days'] ?? '3', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 30]]);
    if ($days === false) $e['valid_days'] = 'Choose 1 to 30 days.';
    if (mb_strlen((string)($in['note'] ?? '')) > 2000) $e['note'] = 'Keep the note under 2000 characters.';
    if ($e) return [null, $e];
    return [['property_id' => $p['id'], 'enquiry_id' => $enq['id'], 'token' => random_token(24), 'guest_name' => $enq['name'], 'guest_email' => $enq['email'], 'guest_phone' => $enq['phone'],
        'lang' => $enq['lang'], 'check_in' => $search['check_in'], 'check_out' => $search['check_out'], 'adults' => (int)$in['adults'], 'children' => (int)($in['children'] ?: 0),
        'rooms' => e_json($rooms), 'total' => from_cents(to_cents($total)), 'currency' => $p['currency'], 'note' => trim((string)($in['note'] ?? '')) ?: null,
        'expires_at' => date('Y-m-d H:i:s', time() + $days * 86400), 'status' => 'sent', 'created_by' => current_user()['id'] ?? null, 'created_at' => now(), 'updated_at' => now()], []];
}

function send_quote(array $p, array $enq, array $row): array
{
    $id = insert('quotes', $row);
    update_where('enquiries', ['status' => 'quoted', 'updated_at' => now()], 'id = ? AND property_id = ?', [$enq['id'], $p['id']]);
    $qt = row('SELECT * FROM quotes WHERE id = ? AND property_id = ?', [$id, $p['id']]);
    log_activity('quote.sent', ['property_id' => (int)$p['id'], 'entity_type' => 'quote', 'entity_id' => $id, 'meta' => ['total' => $qt['total'], 'check_in' => $qt['check_in']]]);
    with_lang($qt['lang'] ?: 'en', function () use ($p, $qt) {
        $subject = t('Your quote from {property}', ['property' => $p['name']]);
        $paras = [t('Hello {guest_name},', ['guest_name' => $qt['guest_name']]),
            t('Thank you for your question. We can offer {check_in} to {check_out} for {total}. Book through the link before {expires} to secure this price. The rooms are not reserved until you book.',
                ['check_in' => ldate($qt['check_in'], true), 'check_out' => ldate($qt['check_out'], true), 'total' => money($qt['total'], $qt['currency']), 'expires' => ldate(substr($qt['expires_at'], 0, 10), true)])];
        if ($qt['note']) $paras[] = $qt['note'];
        $lq = ($qt['lang'] ?: 'en') !== 'en' ? '?lang=' . $qt['lang'] : '';
        queue_email($p, null, $qt['guest_email'], 'guest_quote', $subject, guest_plain_html($p, $subject, $paras, guest_url($p, '/quote/' . $qt['token']) . $lq, t('See the quote')), ['reply_to' => property_contact_email($p)]);
    });
    return $qt;
}

function quote_is_open(array $qt): bool { return $qt['status'] === 'sent' && $qt['expires_at'] > now(); }

/**
 * The guest books a quote: the rooms are held like any website booking (availability checked now), at the quoted total.
 * Returns the booking, which then goes through the normal review and payment. Throws HoldConflict when the rooms are gone.
 */
function accept_quote(array $p, array $qt): array
{
    // Booked before and still going: back to that booking instead of a second one.
    if ($qt['booking_id'] && ($b = row("SELECT * FROM bookings WHERE id = ? AND property_id = ? AND status NOT IN ('expired', 'cancelled')", [$qt['booking_id'], $p['id']]))) return $b;
    if (!in_array($qt['status'], ['sent', 'accepted'], true) || $qt['expires_at'] <= now()) throw new HoldConflict('This quote has ended. Please contact us for a new one.');
    [$search, $err] = validate_search($p, ['check_in' => $qt['check_in'], 'check_out' => $qt['check_out'], 'adults' => (string)$qt['adults'], 'children' => (string)$qt['children']]);
    if ($err) throw new HoldConflict('This quote has ended. Please contact us for a new one.');
    $b = create_hold($p, $search, json_decode($qt['rooms'], true), ['name' => $qt['guest_name'], 'email' => $qt['guest_email'], 'phone' => (string)$qt['guest_phone'], 'country' => null],
        'website', ['enforce_lead' => false]);
    $pb = json_decode((string)$b['price_breakdown'], true);
    $engine = to_cents($b['total']);
    $total = to_cents($qt['total']);
    $deposit = $engine > 0 ? (int)round(to_cents($b['deposit_due']) * $total / $engine) : 0;
    $pb['engine_total'] = $b['total'];
    $pb['override_total'] = $qt['total'];
    q("DELETE FROM promotion_uses WHERE property_id = ? AND booking_id = ? AND status = 'held'", [$p['id'], $b['id']]); // the quoted price replaces any deal
    update_where('bookings', ['total' => $qt['total'], 'discount' => '0.00', 'promo_code' => null, 'promotion_id' => null, 'deposit_due' => from_cents($deposit),
        'balance_due' => from_cents($total - $deposit), 'override_reason' => 'Quote #' . $qt['id'], 'price_breakdown' => e_json($pb)], 'id = ? AND property_id = ?', [$b['id'], $p['id']]);
    update_where('quotes', ['status' => 'accepted', 'booking_id' => $b['id'], 'updated_at' => now()], 'id = ? AND property_id = ?', [$qt['id'], $p['id']]);
    if ($qt['enquiry_id']) update_where('enquiries', ['status' => 'booked', 'updated_at' => now()], 'id = ? AND property_id = ?', [$qt['enquiry_id'], $p['id']]);
    log_activity('quote.accepted', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'quote', 'entity_id' => (int)$qt['id'], 'meta' => ['reference' => $b['reference']]]);
    return reload_booking($b);
}

function quote_rooms_text(int $pid, array $qt): string
{
    $names = array_column(rows('SELECT id, name FROM room_types WHERE property_id = ?', [$pid]), 'name', 'id');
    return implode(', ', array_map(fn($id, $n) => ($n > 1 ? $n . ' × ' : '') . ($names[$id] ?? '?'), array_keys(json_decode($qt['rooms'], true)), json_decode($qt['rooms'], true)));
}
