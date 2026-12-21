<?php
declare(strict_types=1);

// Super admin: who signed up on the website, and how far they got.
if (is_post() && post('do') === 'resend') {
    $s = row("SELECT * FROM signups WHERE id = ? AND outcome = 'created'", [(int)post('signup')]);
    $link = $s && $s['user_id'] ? signup_send_link((int)$s['user_id']) : null;
    if ($link) { flash('Set-password email sent again.'); flash_link('Link (send it on WhatsApp if the email doesn\'t arrive):', $link); log_activity('signup.link_resent', ['property_id' => (int)$s['property_id'], 'entity_type' => 'user', 'entity_id' => (int)$s['user_id']]); }
    else flash('This owner has already set a password.', 'warn');
    redirect('/admin/signups');
}

$list = signup_rows();
layout_start('Sign-ups', ['zone' => 'admin', 'active' => '/admin/signups']);
page_head('Sign-ups', 'Properties listed from the website (/join). Each starts as a private draft.', signup_open() ? badge('Sign-up page open', 'ok') : badge('Sign-up page closed — switch on "Sign-up page" in Features'));
?>
<section class="card">
<?php if (!$list): ?><p class="muted">No sign-ups yet.</p><?php else: ?>
  <div class="table-wrap"><table class="table"><thead><tr><th>When</th><th>Property</th><th>Owner</th><th class="num">Rooms</th><th>Progress</th><th></th></tr></thead><tbody>
  <?php foreach ($list as $s): ?>
    <tr><td class="small"><?= h(nice_datetime($s['created_at'])) ?></td>
      <td><?php if ($s['property_id']): ?><a href="/admin/properties/<?= (int)$s['property_id'] ?>"><?= h($s['property_name']) ?></a><?php else: ?><?= h($s['property_name']) ?><?php endif; ?>
        <br><span class="muted small"><?= h(PROPERTY_TYPES[$s['property_type']] ?? $s['property_type']) ?><?= $s['city'] ? ' · ' . h($s['city']) : '' ?></span></td>
      <td><?= h($s['name']) ?><br><span class="muted small"><?= h($s['email']) ?><?= $s['phone'] ? ' · ' . h($s['phone']) : '' ?></span></td>
      <td class="num"><?= (int)$s['rooms'] ?></td>
      <td><?php
        if ($s['outcome'] === 'existing_account') echo badge('Already had an account', 'warn');
        elseif (!$s['property_id']) echo badge('Property deleted');
        elseif ($s['property_status'] === 'active') echo badge('Live', 'ok');
        elseif (!$s['has_password']) echo badge('Password not set', 'warn');
        else echo badge('Setting up') . ($s['last_login_at'] ? '<br><span class="muted small">last sign-in ' . h(nice_datetime($s['last_login_at'])) . '</span>' : '');
      ?></td>
      <td><?php if ($s['outcome'] === 'created' && $s['property_id'] && !$s['has_password']): ?><form method="post" action="/admin/signups" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="resend"><input type="hidden" name="signup" value="<?= (int)$s['id'] ?>"><button class="link-btn" type="submit">Resend link</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
<?php endif; ?>
</section>
<?php layout_end();
