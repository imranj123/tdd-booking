<?php
declare(strict_types=1);

if ($u = current_user()) redirect(home_path_for($u));

$err = '';
$email = mb_strtolower(post('email'));
if (is_post()) {
    $pass = (string)($_POST['password'] ?? '');
    if (login_blocked($email)) {
        $err = 'Too many attempts. Wait 15 minutes, or reset your password.';
    } else {
        $user = $email !== '' ? row('SELECT * FROM users WHERE email = ?', [$email]) : null;
        if ($user && $user['password_hash'] && password_verify($pass, $user['password_hash'])) {
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $user['id']]);
                $user = row('SELECT * FROM users WHERE id = ?', [$user['id']]);
            }
            login_user($user, post('remember') === '1');
            redirect(safe_path(post('next')) ?? home_path_for($user));
        }
        log_activity('auth.login_failed', ['user_id' => $user['id'] ?? null, 'meta' => ['email' => $email]]);
        $err = $user && !$user['password_hash']
            ? 'This account hasn\'t set a password yet. Use the link in your invite email, or reset your password below.'
            : 'That email and password don\'t match.';
    }
}

layout_start('Sign in');
?>
<div class="card narrow auth">
  <p class="eyebrow"><?= BRAND ?></p>
  <h1>Sign in</h1>
  <?php if ($err): ?><div class="flash err" role="alert"><?= h($err) ?></div><?php endif; ?>
  <form method="post" action="/login" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= h(safe_path(query('next') ?: post('next')) ?? '') ?>">
    <div class="field"><label for="email">Email</label><input id="email" name="email" type="email" autocomplete="username" required value="<?= h($email) ?>" autofocus></div>
    <div class="field"><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required></div>
    <div class="field check"><label><input type="checkbox" name="remember" value="1"> Keep me signed in for 30 days</label></div>
    <button class="btn pri block" type="submit">Sign in</button>
  </form>
  <p class="center small"><a href="/forgot-password">Forgot your password?</a></p>
</div>
<?php layout_end();
