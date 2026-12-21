<?php
declare(strict_types=1);

// Phase 5: support tickets between a property and the platform team (feature `support_tickets`). Text only, no uploads.
// Internal notes (`support_messages.internal = 1`) are for super admins only and never reach a property screen or email.

const TICKET_STATUSES = ['open' => 'Waiting for us', 'answered' => 'Answered', 'closed' => 'Closed'];

function open_ticket(int $pid, int $userId, string $subject, string $body): array
{
    $subject = trim($subject);
    $body = trim($body);
    $e = [];
    if (mb_strlen($subject) < 3 || mb_strlen($subject) > 150) $e['subject'] = 'Write a short subject.';
    if (mb_strlen($body) < 5 || mb_strlen($body) > 5000) $e['body'] = 'Write your message (up to 5000 characters).';
    if (!$e && (int)val('SELECT COUNT(*) FROM support_tickets WHERE property_id = ? AND created_at >= ?', [$pid, date('Y-m-d H:i:s', time() - 3600)]) >= 5) $e['subject'] = 'You opened several tickets in the last hour. Please add to an open one.';
    if ($e) return [null, $e];
    $id = insert('support_tickets', ['property_id' => $pid, 'opened_by' => $userId, 'subject' => $subject, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(), 'last_message_at' => now()]);
    insert('support_messages', ['property_id' => $pid, 'ticket_id' => $id, 'user_id' => $userId, 'from_staff' => 0, 'internal' => 0, 'body' => $body, 'created_at' => now()]);
    log_activity('support.opened', ['property_id' => $pid, 'entity_type' => 'support_ticket', 'entity_id' => $id, 'meta' => ['subject' => $subject]]);
    support_notify_staff($pid, $id, 'New support ticket: ' . $subject, $body);
    return [$id, []];
}

/** A message on a ticket. $staff = from the platform team; $internal = staff-only note. Returns an error or null. */
function ticket_reply(array $t, int $userId, string $body, bool $staff, bool $internal = false): ?string
{
    $body = trim($body);
    if (mb_strlen($body) < 2 || mb_strlen($body) > 5000) return 'Write your message (up to 5000 characters).';
    $internal = $staff && $internal;
    insert('support_messages', ['property_id' => $t['property_id'], 'ticket_id' => $t['id'], 'user_id' => $userId, 'from_staff' => $staff ? 1 : 0, 'internal' => $internal ? 1 : 0, 'body' => $body, 'created_at' => now()]);
    if ($internal) return null;
    update_where('support_tickets', ['status' => $staff ? 'answered' : 'open', 'updated_at' => now(), 'last_message_at' => now()], 'id = ? AND property_id = ?', [$t['id'], $t['property_id']]);
    log_activity($staff ? 'support.answered' : 'support.replied', ['property_id' => (int)$t['property_id'], 'entity_type' => 'support_ticket', 'entity_id' => (int)$t['id']]);
    if ($staff) {
        $p = row('SELECT * FROM properties WHERE id = ?', [$t['property_id']]);
        $to = (string)val('SELECT email FROM users WHERE id = ?', [$t['opened_by']]);
        if ($to && $p) queue_email($p, null, $to, 'support_answer', 'Reply to your ticket: ' . $t['subject'],
            mail_layout('Reply to your ticket', '<p><b>' . h($t['subject']) . '</b></p><p>' . nl2br(h($body)) . '</p>', 'Open the ticket', app_url('/dashboard/support/' . (int)$t['id'])), ['from_name' => BRAND]);
    } else support_notify_staff((int)$t['property_id'], (int)$t['id'], 'Ticket reply: ' . $t['subject'], $body);
    return null;
}

function set_ticket_status(array $t, string $status): void
{
    if (!isset(TICKET_STATUSES[$status])) return;
    update_where('support_tickets', ['status' => $status, 'updated_at' => now()], 'id = ? AND property_id = ?', [$t['id'], $t['property_id']]);
}

/** Messages a property may see: never internal notes. */
function ticket_messages(array $t, bool $withInternal): array
{
    return rows('SELECT m.*, u.name AS user_name FROM support_messages m LEFT JOIN users u ON u.id = m.user_id WHERE m.property_id = ? AND m.ticket_id = ?'
        . ($withInternal ? '' : ' AND m.internal = 0') . ' ORDER BY m.id', [$t['property_id'], $t['id']]);
}

function support_notify_staff(int $pid, int $ticketId, string $subject, string $body): void
{
    $p = row('SELECT * FROM properties WHERE id = ?', [$pid]);
    if (!$p || $p['is_demo']) return;
    foreach (array_column(rows('SELECT email FROM users WHERE is_super_admin = 1'), 'email') as $to) {
        queue_email($p, null, $to, 'support_staff', $subject . ' (' . $p['name'] . ')',
            mail_layout($subject, '<p>' . nl2br(h($body)) . '</p>', 'Open the ticket', app_url('/admin/support/' . $ticketId)), ['from_name' => BRAND]);
    }
}
