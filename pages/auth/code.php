<?php
declare(strict_types=1);

// Second step of signing in.
if ($u = current_user()) redirect(home_path_for($u));
$u = two_step_user();
if (!$u) {
    flash('Please sign in again.', 'info');
    redirect('/login');
}
$err = '';
if (is_post()) {
    $err = check_two_step($u, post('code')) ?? '';
    if ($err === '') {
        $s = $_SESSION['two_step'];
        unset($_SESSION['two_step']);
        login_user($u, $s['remember']);
        $left = (int)val('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$u['id']]);
        if ($left < 3) flash("You have $left recovery codes left. Make new ones under My account.", 'info');
        redirect($s['next'] ?? home_path_for($u));
    }
}
layout_start('Enter your code');
?>
<div class="card narrow auth">
  <p class="eyebrow"><?= BRAND ?></p>
  <h1>Enter your code</h1>
  <p class="muted">Open your authenticator app and type the 6-digit code. Lost your phone? Use one of your recovery codes.</p>
  <?php if ($err): ?><div class="flash err" role="alert"><?= h($err) ?></div><?php endif; ?>
  <form method="post" action="/login/code" class="form"><?= csrf_field() ?>
    <div class="field"><label for="code">Code</label><input id="code" name="code" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" maxlength="20" required autofocus></div>
    <button class="btn pri block" type="submit">Sign in</button>
  </form>
  <p class="center small"><a href="/login">Start again</a></p>
</div>
<?php layout_end();
