<?php
declare(strict_types=1);

$sent = false;
$email = mb_strtolower(post('email'));
if (is_post()) {
    $user = filter_var($email, FILTER_VALIDATE_EMAIL) ? row('SELECT * FROM users WHERE email = ?', [$email]) : null;
    // At most one reset email per account every 2 minutes.
    if ($user && !$user['is_demo'] && !val("SELECT id FROM password_tokens WHERE user_id = ? AND purpose = 'reset' AND created_at > ?", [$user['id'], date('Y-m-d H:i:s', time() - 120)])) {
        $link = reset_link(create_password_token((int)$user['id'], 'reset'));
        try {
            send_mail($user['email'], 'Reset your ' . BRAND . ' password', mail_layout('Reset your password',
                '<p>Hi ' . h($user['name']) . ',</p><p>Someone (hopefully you) asked to reset your password. This link works for 60 minutes and only once. If it wasn\'t you, ignore this email.</p>',
                'Choose a new password', $link));
        } catch (Throwable $e) {
            error_log('[tdd-booking] reset mail failed: ' . $e->getMessage());
        }
        log_activity('auth.password_reset_requested', ['user_id' => (int)$user['id']]);
    }
    $sent = true; // Same answer whether or not the account exists.
}

layout_start('Reset password');
?>
<div class="card narrow auth">
  <p class="eyebrow"><?= BRAND ?></p>
  <h1>Reset your password</h1>
  <?php if ($sent): ?>
    <div class="flash ok" role="status">If <b><?= h($email) ?></b> has an account, we've emailed a reset link. It works for 60 minutes.</div>
    <p class="center small"><a href="/login">Back to sign in</a></p>
  <?php else: ?>
    <p class="muted">Enter your email and we'll send you a link to choose a new password.</p>
    <form method="post" action="/forgot-password" class="form">
      <?= csrf_field() ?>
      <div class="field"><label for="email">Email</label><input id="email" name="email" type="email" required autofocus value="<?= h($email) ?>"></div>
      <button class="btn pri block" type="submit">Send reset link</button>
    </form>
    <p class="center small"><a href="/login">Back to sign in</a></p>
  <?php endif; ?>
</div>
<?php layout_end();
