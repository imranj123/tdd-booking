<?php
declare(strict_types=1);

// Used for both /reset-password and /invite (accept invite = set first password).
$purpose = request_path() === '/invite' ? 'invite' : 'reset';
$tokenStr = is_post() ? post('token') : query('token');
$token = find_password_token($tokenStr, $purpose);
$err = '';

if ($token && is_post()) {
    $pass = (string)($_POST['password'] ?? '');
    $err = password_problem($pass, (string)($_POST['password_confirm'] ?? '')) ?? '';
    if ($err === '') {
        set_user_password((int)$token['user_id'], $pass);
        log_activity($purpose === 'invite' ? 'auth.invite_accepted' : 'auth.password_reset', ['user_id' => (int)$token['user_id']]);
        $user = row('SELECT * FROM users WHERE id = ?', [$token['user_id']]);
        login_user($user);
        flash($purpose === 'invite' ? 'Welcome! Your password is set.' : 'Your password has been changed.');
        redirect(home_path_for($user));
    }
}

layout_start($purpose === 'invite' ? 'Accept invite' : 'Choose a new password');
?>
<div class="card narrow auth">
  <p class="eyebrow"><?= BRAND ?></p>
  <?php if (!$token): ?>
    <h1>This link has expired</h1>
    <p class="muted">Links work once, and only for a limited time. <?= $purpose === 'invite' ? 'Ask whoever invited you to send a new invite, or reset your password.' : 'Request a new one.' ?></p>
    <p><a class="btn pri" href="/forgot-password">Get a new link</a></p>
  <?php else: ?>
    <h1><?= $purpose === 'invite' ? 'Set your password' : 'Choose a new password' ?></h1>
    <p class="muted">For <b><?= h($token['email']) ?></b>. Use at least <?= PASSWORD_MIN ?> characters.</p>
    <?php if ($err): ?><div class="flash err" role="alert"><?= h($err) ?></div><?php endif; ?>
    <form method="post" action="<?= $purpose === 'invite' ? '/invite' : '/reset-password' ?>" class="form">
      <?= csrf_field() ?>
      <input type="hidden" name="token" value="<?= h($tokenStr) ?>">
      <div class="field"><label for="password">New password</label><input id="password" name="password" type="password" autocomplete="new-password" minlength="<?= PASSWORD_MIN ?>" required autofocus></div>
      <div class="field"><label for="password_confirm">Type it again</label><input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" minlength="<?= PASSWORD_MIN ?>" required></div>
      <button class="btn pri block" type="submit">Save password and sign in</button>
    </form>
  <?php endif; ?>
</div>
<?php layout_end();
