<?php
declare(strict_types=1);

$u = current_user();
$errors = [];
$values = ['name' => $u['name'], 'email' => $u['email'], 'phone' => $u['phone']];
$defs = [
    'name' => ['label' => 'Your name', 'required' => true, 'maxlen' => 120],
    'email' => ['label' => 'Email (your login)', 'type' => 'email', 'required' => true, 'maxlen' => 190],
    'phone' => ['label' => 'Phone', 'type' => 'tel'],
];

if (is_post()) {
    if (!password_verify((string)($_POST['current_password'] ?? ''), (string)$u['password_hash'])) {
        $errors['current_password'] = 'Your current password is wrong.';
    }
    [$data, $e] = validate_fields($defs, ['name', 'email', 'phone'], $_POST);
    $errors += $e;
    if (!isset($errors['email']) && val('SELECT id FROM users WHERE email = ? AND id <> ?', [$data['email'], $u['id']])) $errors['email'] = 'Another account uses this email.';
    $newPass = (string)($_POST['new_password'] ?? '');
    if ($newPass !== '' && ($p = password_problem($newPass, (string)($_POST['new_password_confirm'] ?? '')))) $errors['new_password'] = $p;

    if (!$errors) {
        update_where('users', $data, 'id = ?', [$u['id']]);
        if ($newPass !== '') {
            set_user_password((int)$u['id'], $newPass);
            $_SESSION['pwv'] = pw_fingerprint(row('SELECT * FROM users WHERE id = ?', [$u['id']]));
        }
        log_activity('account.updated', ['entity_type' => 'user', 'entity_id' => (int)$u['id'], 'meta' => ['email_changed' => $data['email'] !== $u['email'], 'password_changed' => $newPass !== '']]);
        flash('Your account is saved.');
        redirect('/account');
    }
    $values = $data + $values;
}

layout_start('My account', ['zone' => $u['is_super_admin'] ? 'admin' : 'bare']);
page_head('My account');
?>
<form method="post" action="/account" class="card form narrow-left">
  <?= csrf_field() ?>
  <?= fields($defs, ['name', 'email', 'phone'], $values, $errors) ?>
  <h2>Change password</h2>
  <p class="muted small">Leave blank to keep your current password.</p>
  <?= field('new_password', ['label' => 'New password', 'type' => 'password'], null, $errors['new_password'] ?? null) ?>
  <?= field('new_password_confirm', ['label' => 'Type it again', 'type' => 'password'], null) ?>
  <hr>
  <?= field('current_password', ['label' => 'Current password (to confirm any change)', 'type' => 'password', 'required' => true, 'autocomplete' => 'current-password'], null, $errors['current_password'] ?? null) ?>
  <div class="form-actions"><button class="btn pri" type="submit">Save</button><a class="btn ghost" href="<?= h(home_path_for($u)) ?>">Back</a></div>
</form>
<section class="card narrow-left"><div class="card-head"><h2>Two-step sign-in</h2><?= two_step_on($u) ? badge('On', 'ok') : badge('Off') ?></div>
  <p class="muted">Ask for a code from your phone as well as your password.</p><a class="btn" href="/account/two-step"><?= two_step_on($u) ? 'Change' : 'Set it up' ?></a></section>
<?php layout_end();
