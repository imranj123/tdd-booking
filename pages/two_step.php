<?php
declare(strict_types=1);

// My account → two-step sign-in. Every change needs the password; once it is on, a code too.
$u = current_user();
$uid = (int)$u['id'];
$on = two_step_on($u);
$self = '/account/two-step';
$err = '';
$codes = null;
if (is_post()) {
    $do = post('do');
    $pass = password_verify((string)($_POST['current_password'] ?? ''), (string)$u['password_hash']);
    if ($do === 'cancel') {
        unset($_SESSION['totp_new']);
        redirect($self);
    } elseif ($do === 'confirm' && !$on && !empty($_SESSION['totp_new'])) {
        $codes = enable_two_step($u, (string)decrypt_secret($_SESSION['totp_new'], "user:totp-new:$uid"), post('code'));
        if (!$codes) $err = 'That code isn\'t right. Check that the time on your phone is set automatically, then try the newest code.';
        else unset($_SESSION['totp_new']);
    } elseif (in_array($do, ['start', 'codes', 'off'], true) && !$pass) {
        $err = 'Your current password is wrong.';
    } elseif ($do === 'start' && !$on) {
        $_SESSION['totp_new'] = encrypt_secret(new_totp_secret(), "user:totp-new:$uid");
        redirect($self);
    } elseif (in_array($do, ['codes', 'off'], true) && $on) {
        $err = check_two_step($u, post('code')) ?? '';
        if ($err === '' && $do === 'codes') {
            $codes = new_recovery_codes($uid);
            log_activity('auth.recovery_codes_new', ['user_id' => $uid]);
        } elseif ($err === '') {
            disable_two_step($u);
            $_SESSION['pwv'] = pw_fingerprint(row('SELECT * FROM users WHERE id = ?', [$uid]));
            flash('Two-step sign-in is off.');
            redirect($self);
        }
    } else redirect($self);
    if ($codes) {
        $u = row('SELECT * FROM users WHERE id = ?', [$uid]);
        $_SESSION['pwv'] = pw_fingerprint($u); // this device stays signed in
    }
}
$secret = !$on && !$codes && !empty($_SESSION['totp_new']) ? (string)decrypt_secret($_SESSION['totp_new'], "user:totp-new:$uid") : null;
$left = $on ? (int)val('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$uid]) : 0;
$password = field('current_password', ['label' => 'Current password', 'type' => 'password', 'required' => true, 'autocomplete' => 'current-password'], null);
$code = '<div class="field"><label for="code">Code from the app</label><input id="code" name="code" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" maxlength="20" required></div>';

layout_start('Two-step sign-in', ['zone' => $u['is_super_admin'] ? 'admin' : 'bare']);
page_head('Two-step sign-in', 'After your password, you also type a code from an app on your phone. A stolen password is then not enough to get in.', '<a class="btn ghost" href="/account">Back to my account</a>');
if ($err) echo '<div class="flash err" role="alert">' . h($err) . '</div>';
?>
<?php if ($codes): ?>
<section class="card narrow-left"><h2>Save your recovery codes</h2>
  <p>Each code works once, if you lose your phone. <b>They are only shown now.</b> Keep them in your password manager or print them.</p>
  <pre><?= h(implode("\n", $codes)) ?></pre>
  <a class="btn pri" href="<?= h(home_path_for($u)) ?>">I have saved them</a></section>
<?php elseif ($on): ?>
<form method="post" action="<?= h($self) ?>" class="card form narrow-left"><?= csrf_field() ?>
  <div class="card-head"><h2>It is on</h2><?= badge('On', 'ok') ?></div>
  <p class="muted"><?= $left ?> of 10 recovery codes left.</p>
  <?= $password . $code ?>
  <div class="form-actions"><button class="btn pri" type="submit" name="do" value="codes">Make new recovery codes</button><button class="btn ghost" type="submit" name="do" value="off">Switch it off</button></div>
</form>
<?php elseif ($secret !== null): $uri = 'otpauth://totp/' . rawurlencode(BRAND . ':' . $u['email']) . '?secret=' . $secret . '&issuer=' . rawurlencode(BRAND); ?>
<section class="card narrow-left"><h2>Add it to your app</h2>
  <p>In Google Authenticator, Microsoft Authenticator or your password manager, add an account, choose "enter a setup key" and type this key:</p>
  <pre><?= h(implode(' ', str_split($secret, 4))) ?></pre>
  <p class="muted small">Type: time-based. Account name: <?= h(BRAND) ?>. On your phone right now? <a href="<?= h($uri) ?>">Open it in your app</a>.</p>
  <form method="post" action="<?= h($self) ?>" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="confirm"><?= $code ?><button class="btn pri" type="submit">Switch it on</button></form>
  <form method="post" action="<?= h($self) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="cancel"><p><button class="btn ghost" type="submit">Cancel</button></p></form></section>
<?php else: ?>
<form method="post" action="<?= h($self) ?>" class="card form narrow-left"><?= csrf_field() ?><input type="hidden" name="do" value="start">
  <div class="card-head"><h2>It is off</h2><?= badge('Off') ?></div>
  <p class="muted">You need an authenticator app on your phone. Switching this on signs you out on your other devices.</p>
  <?= $password ?><button class="btn pri" type="submit">Set it up</button></form>
<?php endif;
layout_end();
