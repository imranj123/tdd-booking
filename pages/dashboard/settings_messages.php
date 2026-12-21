<?php
declare(strict_types=1);

// Settings → Guest emails: which automatic emails go out, when, and with what text.
$pid = tenant_id();
$set = guest_message_settings($pid);
$errors = [];
if (is_post()) {
    $new = [];
    foreach (GUEST_MESSAGE_KINDS as $k => $d) {
        $days = filter_var($_POST[$k . '_days'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 60]]);
        if ($days === false) $errors[$k . '_days'] = 'Choose 0 to 60 days.';
        $subject = trim((string)($_POST[$k . '_subject'] ?? ''));
        $body = trim((string)($_POST[$k . '_body'] ?? ''));
        if (mb_strlen($subject) > 200) $errors[$k . '_subject'] = 'Keep the subject under 200 characters.';
        if (mb_strlen($body) > 5000) $errors[$k . '_body'] = 'Keep the text under 5000 characters.';
        $new[$k] = ['is_enabled' => ($_POST[$k . '_on'] ?? '') === '1' ? 1 : 0, 'days' => (int)$days, 'subject' => $subject, 'body' => $body];
    }
    if (!$errors) {
        foreach ($new as $k => $r) q('INSERT INTO guest_message_settings (property_id, kind, is_enabled, days, subject, body, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled), days = VALUES(days), subject = VALUES(subject), body = VALUES(body), updated_at = VALUES(updated_at)',
            [$pid, $k, $r['is_enabled'], $r['days'], $r['subject'] ?: null, $r['body'] ?: null, now()]);
        $changes = change_set(array_map(fn($r) => e_json($r), $set), array_map(fn($r) => e_json($r), $new));
        log_activity('settings.updated', ['property_id' => $pid, 'entity_type' => 'property', 'entity_id' => $pid, 'meta' => ['section' => 'Guest emails', 'fields' => array_keys($changes)]]);
        flash('Saved.');
        redirect('/dashboard/settings/messages');
    }
    $set = $new;
}
layout_start('Guest emails', ['zone' => 'dashboard', 'active' => '/dashboard/settings']);
page_head('Settings', 'Automatic emails to guests. They are written when they are sent, from the booking as it is then.');
settings_tabs('/dashboard/settings/messages');
if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
?>
<form method="post" action="/dashboard/settings/messages" class="stack"><?= csrf_field() ?>
<?php foreach (GUEST_MESSAGE_KINDS as $k => $d): $s = $set[$k]; ?>
<section class="card form"><div class="card-head"><h2><?= h($d['name']) ?></h2><?= $s['is_enabled'] ? badge('On', 'ok') : badge('Off') ?></div>
  <?= field($k . '_on', ['label' => 'Send this email', 'type' => 'checkbox'], $s['is_enabled'] ? '1' : '0') ?>
  <?= field($k . '_days', ['label' => 'Days (' . $d['when'] . ')', 'type' => 'int', 'required' => true], $s['days'], $errors[$k . '_days'] ?? null) ?>
  <?= field($k . '_subject', ['label' => 'Subject', 'maxlen' => 200, 'placeholder' => $d['subject']], $s['subject'], $errors[$k . '_subject'] ?? null) ?>
  <?= field($k . '_body', ['label' => 'Text', 'type' => 'textarea', 'rows' => 6, 'placeholder' => implode("\n\n", $d['body'])], $s['body'], $errors[$k . '_body'] ?? null) ?>
</section>
<?php endforeach; ?>
<section class="card"><p class="small">Leave the subject and text empty to use ours, in each guest's own language. Your own text is sent as you write it, in every language.
  These words are filled in: <code>{guest_name}</code> <code>{property}</code> <code>{reference}</code> <code>{check_in}</code> <code>{check_out}</code> <code>{check_in_time}</code> <code>{balance}</code>.</p>
  <p class="small muted">Never sent for test bookings or Airbnb and Booking.com bookings. Guests can turn off the after-stay email with a link in it; booking emails always go out.</p>
  <div class="form-actions"><button class="btn pri" type="submit">Save</button></div></section>
</form>
<?php layout_end();
