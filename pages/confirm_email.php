<?php
declare(strict_types=1);

// Link sent to a new login email. Only the signed-in owner of the account can use it, so nobody can be tricked into
// confirming their address for someone else's account.
$u = current_user();
$tokenStr = is_post() ? post('token') : query('token');
$token = find_password_token($tokenStr, 'email');
if ($token && (int)$token['user_id'] !== (int)$u['id']) $token = null;

if ($token && is_post()) {
    $new = (string)$token['new_email'];
    // Claim the link first, so it works once.
    if (q('UPDATE password_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL', [$token['id']])->rowCount() !== 1) $token = null;
    elseif (val('SELECT id FROM users WHERE email = ? AND id <> ?', [$new, $u['id']])) {
        flash('Another account uses this email.', 'err');
        redirect('/account');
    } else {
        q('UPDATE users SET email = ? WHERE id = ?', [$new, $u['id']]);
        q('UPDATE password_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$u['id']]);
        log_activity('account.updated', ['entity_type' => 'user', 'entity_id' => (int)$u['id'], 'meta' => ['email_changed' => true, 'password_changed' => false]]);
        try {
            send_mail($u['email'], 'Your sign-in email was changed', mail_layout('Your sign-in email was changed',
                '<p>Hi ' . h($u['name']) . ',</p><p>You now sign in to ' . BRAND . ' with <b>' . h($new) . '</b>. If this wasn\'t you, contact ' . BRAND . ' support straight away.</p>'));
        } catch (Throwable $e) { error_log('[tdd-booking] email change notice failed: ' . $e->getMessage()); }
        flash('Your new email is confirmed. Use it to sign in from now on.');
        redirect('/account');
    }
}

layout_start('Confirm your email');
?>
<div class="card narrow auth">
  <p class="eyebrow"><?= BRAND ?></p>
  <?php if (!$token): ?>
    <h1>This link doesn't work</h1>
    <p class="muted">It may be used, older than 60 minutes, or for another account. You are signed in as <b><?= h($u['email']) ?></b>.</p>
    <p><a class="btn pri" href="/account">My account</a></p>
  <?php else: ?>
    <h1>Confirm your new email</h1>
    <p class="muted">You will sign in with <b><?= h($token['new_email']) ?></b> instead of <b><?= h($u['email']) ?></b>.</p>
    <form method="post" action="/confirm-email" class="form"><?= csrf_field() ?><input type="hidden" name="token" value="<?= h($tokenStr) ?>">
      <button class="btn pri block" type="submit">Use this email</button></form>
  <?php endif; ?>
</div>
<?php layout_end();
