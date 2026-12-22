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
        // Always check one password, and always answer the same, so nobody can find out which emails have an account.
        $right = password_verify($pass, $user['password_hash'] ?? '$2y$12$Srq3EXAA75fKzJ19VrrhOuadK1T9eP0nGPPu4iIPofOs5grwnHC76');
        if ($user && $user['password_hash'] && $right) {
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $user['id']]);
                $user = row('SELECT * FROM users WHERE id = ?', [$user['id']]);
            }
            redirect(begin_login($user, post('remember') === '1', safe_path(post('next'))));
        }
        log_activity('auth.login_failed', ['user_id' => $user['id'] ?? null, 'meta' => ['email' => $email]]);
        $err = 'That email and password don\'t match. New here? Set your password with the link in your invite email, or use "Forgot your password?" below.';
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
