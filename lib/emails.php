<?php
declare(strict_types=1);

// Queued emails: every message is written to email_log first, sent at once, retried from cron on failure.

const EMAIL_MAX_ATTEMPTS = 5;

const GUEST_EMAILS = [
    'confirmation' => ['Your booking is confirmed', 'Thank you! Your booking is confirmed. Your voucher is attached.', true],
    'request_received' => ['We received your booking request', 'Thank you! The property will confirm your booking shortly.', false],
    'request_expired' => ['Your booking request has expired', 'The property did not confirm your request in time, so the dates were released. You are welcome to book again or contact the property.', false],
    'payment_failed' => ['Your payment did not go through', 'Your payment was not completed, so the dates were released. You are welcome to book again.', false],
    'cancelled' => ['Your booking was cancelled', 'Your booking has been cancelled. If a refund is due, the property will arrange it with you directly.', false],
    'changed' => ['Your booking has been changed', 'Your booking has been changed. Here are the new details. Your updated voucher is attached.', true],
    'change_declined' => ['Your change request', 'The property could not make the change you asked for, so your booking stays as it was. Please contact the property if you have questions.', false],
];
const OWNER_EMAILS = [
    'new_booking' => ['New booking', 'A new booking has been confirmed.'],
    'slip_uploaded' => ['Bank slip to check', 'The guest uploaded a bank transfer slip. Check that the money reached your account, then accept or decline the slip on the booking.'],
    'approval_needed' => ['Booking waiting for your approval', 'A guest chose to pay later. Please approve or decline this booking in your dashboard.'],
    'approval_reminder' => ['Reminder: a booking is waiting for you', 'This request has not been answered yet. Approve or decline it soon, or it ends by itself and its dates become free again.'],
    'approval_expired' => ['Booking request expired', 'This request was not answered in time, so it has ended and its dates are free again. Contact the guest if you still want to host them.'],
    'cancelled' => ['Booking cancelled', 'This booking was cancelled and its dates are free again.'],
    'addon_requested' => ['A guest asked for an extra', 'The guest asked to add an extra to their booking. Open the booking to add it or decline. Nothing has been charged.'],
    'change_request' => ['A guest asked to change their booking', 'The guest asked for new dates or guests. Open the booking to see the new price and approve or decline. Nothing is reserved until you approve.'],
];

function email_html(array $p, string $heading, string $intro, array $b, string $link = '', string $linkText = ''): string
{
    $c1 = h($p['primary_color'] ?: '#0E4A2F');
    $c2 = h($p['secondary_color'] ?: '#D4F26A');
    $rows = '';
    foreach ([t('Reference') => $b['reference'], t('Guest') => $b['guest_name'], t('Check-in') => ldate($b['check_in'], true),
        t('Check-out') => ldate($b['check_out'], true), t('Total') => $b['currency'] . ' ' . number_format((float)$b['total'], 2),
        t('Paid') => $b['currency'] . ' ' . number_format((float)$b['amount_paid'], 2), t('Status') => booking_status_label($b)] as $k => $v) {
        $rows .= '<tr><td style="padding:6px 0;color:#5b6b60">' . h($k) . '</td><td style="padding:6px 0;font-weight:700;text-align:right">' . h((string)$v) . '</td></tr>';
    }
    $pb = json_decode((string)($b['price_breakdown'] ?? ''), true) ?: [];
    if ((float)($b['discount'] ?? 0) > 0) $rows .= '<tr><td style="padding:6px 0;color:#5b6b60">' . h(t('Discount')) . '' . (!empty($b['promo_code']) ? ' (' . h($b['promo_code']) . ')' : '') . '</td><td style="padding:6px 0;font-weight:700;text-align:right;color:#1d7a3e">−' . h($b['currency'] . ' ' . number_format((float)$b['discount'], 2)) . '</td></tr>';
    foreach ($pb['addons'] ?? [] as $a) {
        $info = implode(', ', array_map(fn($k, $v) => "$k: $v", array_keys($a['info'] ?? []), array_values($a['info'] ?? [])));
        $rows .= '<tr><td style="padding:6px 0;color:#5b6b60">' . h(t('Add-on')) . ': ' . h($a['name']) . ((int)$a['quantity'] > 1 && $a['pricing_type'] === 'per_item' ? ' × ' . (int)$a['quantity'] : '') . ($info !== '' ? '<br><small>' . h($info) . '</small>' : '') . '</td><td style="padding:6px 0;font-weight:700;text-align:right">' . h($b['currency'] . ' ' . number_format((float)$a['total'], 2)) . '</td></tr>';
    }
    $btn = $link ? '<p style="margin:24px 0 0"><a href="' . h($link) . '" style="background:' . $c2 . ';color:#10261a;padding:12px 22px;border-radius:999px;text-decoration:none;font-weight:800">' . h($linkText) . '</a></p>' : '';
    return '<div style="background:#F4F7F1;padding:24px;font-family:Arial,sans-serif;color:#10261a"><div style="max-width:560px;margin:auto;background:#fff;border-radius:18px;overflow:hidden">'
        . '<div style="background:' . $c1 . ';color:#fff;padding:20px 24px;font-size:18px;font-weight:800">' . h($p['name']) . '</div>'
        . '<div style="padding:24px"><h1 style="font-size:20px;margin:0 0 8px">' . h($heading) . '</h1><p style="margin:0 0 16px;line-height:1.5">' . h($intro) . '</p>'
        . '<table style="width:100%;border-collapse:collapse;font-size:14px">' . $rows . '</table>' . $btn . '</div></div></div>';
}

function queue_email(array $p, ?array $b, string $to, string $template, string $subject, string $html, array $o = []): int
{
    if (!empty($p['is_demo'])) return 0; // the demo never emails anyone
    $id = insert('email_log', ['property_id' => $p['id'], 'booking_id' => $b['id'] ?? null, 'to_email' => $to, 'template' => $template, 'subject' => mb_substr($subject, 0, 200),
        'html' => $html, 'reply_to' => $o['reply_to'] ?? null, 'from_name' => $o['from_name'] ?? $p['name'], 'attach_voucher' => empty($o['voucher']) ? 0 : 1,
        'status' => 'queued', 'attempts' => 0, 'next_attempt_at' => now(), 'created_at' => now()]);
    send_queued_email($id);
    return $id;
}

function send_queued_email(int $id): bool
{
    $e = row('SELECT * FROM email_log WHERE id = ?', [$id]);
    if (!$e || $e['status'] === 'sent') return true;
    // Claim it first, so two runs at the same moment can't both send it. If this run dies, it is due again in 10 minutes.
    if (q("UPDATE email_log SET next_attempt_at = ? WHERE id = ? AND status = 'queued' AND next_attempt_at <= ?", [date('Y-m-d H:i:s', time() + 600), $id, now()])->rowCount() !== 1) return false;
    $att = [];
    try {
        if ($e['attach_voucher'] && $e['booking_id']) {
            $b = row('SELECT * FROM bookings WHERE id = ? AND property_id = ?', [$e['booking_id'], $e['property_id']]);
            $att[] = ['voucher-' . $b['reference'] . '.pdf', 'application/pdf', voucher_pdf_localised($b, booking_property($b))];
        }
        if (!empty($e['attach_statement_id'])) {
            $st = row('SELECT * FROM statements WHERE id = ? AND property_id = ?', [$e['attach_statement_id'], $e['property_id']]);
            if ($st) $att[] = ['statement-' . $st['number'] . '.pdf', 'application/pdf', statement_pdf($st, row('SELECT * FROM properties WHERE id = ?', [$st['property_id']]))];
        }
        send_mail($e['to_email'], $e['subject'], $e['html'], ['reply_to' => $e['reply_to'], 'from_name' => $e['from_name'], 'attachments' => $att]);
        q("UPDATE email_log SET status = 'sent', attempts = attempts + 1, sent_at = NOW(), error = NULL WHERE id = ?", [$id]);
        return true;
    } catch (Throwable $ex) {
        $n = (int)$e['attempts'] + 1;
        q('UPDATE email_log SET status = ?, attempts = ?, error = ?, next_attempt_at = ? WHERE id = ?',
            [$n >= EMAIL_MAX_ATTEMPTS ? 'failed' : 'queued', $n, mb_substr($ex->getMessage(), 0, 255), date('Y-m-d H:i:s', time() + 300 * $n * $n), $id]);
        return false;
    }
}

// Cron: retry queued emails that are due.
function retry_email_queue(int $limit = 50): int
{
    $n = 0;
    foreach (rows("SELECT id FROM email_log WHERE status = 'queued' AND next_attempt_at <= NOW() ORDER BY id LIMIT " . (int)$limit) as $r) if (send_queued_email((int)$r['id'])) $n++;
    return $n;
}

function property_contact_email(array $p): ?string
{
    return ($p['email'] ?? '') ?: val("SELECT u.email FROM property_users pu JOIN users u ON u.id = pu.user_id WHERE pu.property_id = ? AND pu.role = 'owner' ORDER BY pu.id LIMIT 1", [$p['id']]);
}

function queue_guest_email(array $b, string $template): void
{
    if (!isset(GUEST_EMAILS[$template]) || !$b['guest_email']) return;
    $p = booking_property($b);
    // Guest emails go out in the language the guest booked in.
    with_lang($b['lang'] ?? 'en', function () use ($b, $template, $p) {
        [$subject, $intro, $voucher] = GUEST_EMAILS[$template];
        $subject = t($subject);
        $lq = ($b['lang'] ?? 'en') !== 'en' ? '?lang=' . $b['lang'] : '';
        $html = email_html($p, $subject, t($intro), $b, guest_url($p, '/manage/' . $b['manage_token']) . $lq, t('View your booking'));
        queue_email($p, $b, $b['guest_email'], 'guest_' . $template, $subject . ' — ' . $b['reference'], $html, ['reply_to' => property_contact_email($p), 'voucher' => $voucher]);
    });
}

function queue_owner_email(array $b, string $template): void
{
    $p = booking_property($b);
    $to = property_contact_email($p);
    if (!$to || !isset(OWNER_EMAILS[$template])) return;
    [$subject, $intro] = OWNER_EMAILS[$template];
    $html = with_lang('en', fn() => email_html($p, $subject, $intro, $b, app_url('/dashboard/bookings/' . $b['id']), 'Open booking'));
    queue_email($p, $b, $to, 'owner_' . $template, $subject . ' — ' . $b['reference'], $html, ['reply_to' => $b['guest_email'] ?: null, 'from_name' => BRAND]);
}

// Payment conflicts go to the property's owners and to every super admin.
function queue_conflict_alerts(array $b, string $why, string $what = 'The guest has paid but the booking could not be confirmed automatically. Please contact the guest.'): void
{
    $p = booking_property($b);
    $to = array_column(rows("SELECT DISTINCT u.email FROM users u LEFT JOIN property_users pu ON pu.user_id = u.id AND pu.property_id = ? AND pu.role = 'owner'
        WHERE u.is_super_admin = 1 OR pu.id IS NOT NULL", [$p['id']]), 'email');
    $html = with_lang('en', fn() => email_html($p, 'Payment conflict', $why . ' ' . $what, $b,
        app_url('/dashboard/bookings/' . $b['id']), 'Open booking'));
    if ($c = property_contact_email($p)) $to[] = $c;
    foreach (array_unique(array_map('strtolower', $to)) as $email) queue_email($p, $b, $email, 'conflict_alert', 'Payment conflict — ' . $b['reference'], $html, ['from_name' => BRAND]);
}
