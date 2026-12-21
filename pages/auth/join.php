<?php
declare(strict_types=1);

// Public sign-up: list your property. Closed (404) unless the `self_signup` feature is "On for everyone".
if (!signup_open()) abort(404);
if ($u = current_user()) redirect(home_path_for($u));

$defs = signup_defs();
$values = ['property_type' => 'villa'];
$errors = [];
$done = false;
if (is_post()) {
    [$errors, $outcome] = process_signup($_POST, client_ip());
    if (!$errors) { $done = true; $email = mb_strtolower(trim((string)post('email'))); }
    $values = array_merge($values, array_intersect_key($_POST, $defs));
}

layout_start('List your property');
?>
<div class="card narrow auth">
  <p class="eyebrow"><?= BRAND ?></p>
  <?php if ($done): ?>
    <h1>Check your email</h1>
    <div class="flash ok" role="status">We've sent a link to <b><?= h($email) ?></b>. Open it to choose your password, and the setup guide will start straight away. The link works for 7 days.</div>
    <p class="muted small">Nothing in your inbox after a few minutes? Check spam, or <a href="/forgot-password">send the link again</a>.</p>
  <?php else: ?>
    <h1>List your property</h1>
    <p class="muted">Free to set up. Your booking page stays private until you are ready to go live, and the setup guide walks you through every step.</p>
    <?php if (isset($errors['form'])): ?><div class="flash err" role="alert"><?= h($errors['form']) ?></div><?php elseif ($errors): ?><div class="flash err" role="alert">Please fix the highlighted fields.</div><?php endif; ?>
    <form method="post" action="/join" class="form">
      <?= csrf_field() ?>
      <?= fields($defs, ['name', 'email', 'phone'], $values, $errors) ?>
      <?= fields($defs, ['property_name', 'property_type', 'city', 'rooms'], $values, $errors) ?>
      <div class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
      <div class="field check<?= isset($errors['agree']) ? ' has-error' : '' ?>"><label><input type="checkbox" name="agree" value="1" required> I agree to the terms. Guests pay my property directly; <?= BRAND ?> does not hold guest money. Commission applies only to eligible direct bookings under my plan.</label>
        <?php if (isset($errors['agree'])): ?><p class="error"><?= h($errors['agree']) ?></p><?php endif; ?></div>
      <button class="btn pri block" type="submit">Create my account</button>
    </form>
    <p class="center small">Already have an account? <a href="/login">Sign in</a></p>
  <?php endif; ?>
</div>
<?php layout_end();
