<?php
declare(strict_types=1);

// Everyone on the team can see it; only owners can change it (route post_perm = team.manage).
$pid = tenant_id();
$me = current_user();
$p = current_property();

$roles = feature_on('housekeeping', $pid) ? ROLE_LABELS : array_diff_key(ROLE_LABELS, ['housekeeping' => 1]);
$owners = fn() => (int)val("SELECT COUNT(*) FROM property_users WHERE property_id = ? AND role = 'owner'", [$pid]);

if (is_post()) {
    $do = post('do');
    if ($do === 'invite') {
        $name = post('name');
        $email = mb_strtolower(post('email'));
        $role = post('role');
        if ($name === '' || mb_strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || !isset($roles[$role])) {
            flash('Enter a name, a valid email and a role.', 'err');
            redirect('/dashboard/team');
        }
        if (val('SELECT pu.id FROM property_users pu JOIN users u ON u.id = pu.user_id WHERE pu.property_id = ? AND u.email = ?', [$pid, $email])) {
            flash("$email is already on the team.", 'err');
            redirect('/dashboard/team');
        }
        try {
            [$user, $invited] = add_user_to_property($pid, $name, $email, $role);
            flash($invited ? "Invite sent to $email." : "$email already had an account and has been added.");
        } catch (RuntimeException $e) {
            $user = row('SELECT * FROM users WHERE email = ?', [$email]);
            flash('They were added, but the email didn\'t send. Try "Send invite again" in a few minutes.', 'warn');
        }
        log_activity('team.invited', ['property_id' => $pid, 'entity_type' => 'user', 'entity_id' => (int)$user['id'], 'meta' => ['email' => $email, 'role' => $role]]);
        redirect('/dashboard/team');
    }

    // Membership must belong to THIS property, or it's a 404.
    $m = scoped_find('property_users', (int)post('membership_id'));
    if (!$m) abort(404);
    if ($do === 'resend') {
        $user = row('SELECT * FROM users WHERE id = ?', [$m['user_id']]);
        if ($user['password_hash']) { flash('They already have a password, so they can sign in.', 'info'); redirect('/dashboard/team'); }
        // At most one invite email every 2 minutes.
        if (val("SELECT id FROM password_tokens WHERE user_id = ? AND purpose = 'invite' AND created_at > ?", [$user['id'], date('Y-m-d H:i:s', time() - 120)])) {
            flash('An invite was just sent. Wait 2 minutes before sending another.', 'info');
            redirect('/dashboard/team');
        }
        try {
            send_invite($user, $p, $m['role']);
            flash('Invite sent again to ' . $user['email'] . '.');
        } catch (RuntimeException $e) { flash('The email didn\'t send. Try again in a few minutes.', 'err'); }
    } elseif ($do === 'role') {
        $role = post('role');
        if (!isset($roles[$role])) abort(400);
        if ($m['role'] === 'owner' && $role !== 'owner' && $owners() <= 1) { flash('A property needs at least one owner.', 'err'); redirect('/dashboard/team'); }
        scoped_update('property_users', (int)$m['id'], ['role' => $role]);
        log_activity('team.role_changed', ['property_id' => $pid, 'entity_type' => 'user', 'entity_id' => (int)$m['user_id'], 'meta' => ['from' => $m['role'], 'to' => $role]]);
        flash('Role updated.');
    } elseif ($do === 'remove') {
        if ($m['role'] === 'owner' && $owners() <= 1) { flash('You can\'t remove the last owner.', 'err'); redirect('/dashboard/team'); }
        scoped_delete('property_users', (int)$m['id']);
        log_activity('team.removed', ['property_id' => $pid, 'entity_type' => 'user', 'entity_id' => (int)$m['user_id'], 'meta' => ['role' => $m['role']]]);
        flash('Removed from the team.');
        if ((int)$m['user_id'] === (int)$me['id']) { unset($_SESSION['property_id']); redirect('/dashboard'); }
    } else {
        abort(400);
    }
    redirect('/dashboard/team');
}

$members = rows('SELECT pu.id AS membership_id, pu.role, pu.created_at AS joined_at, u.id, u.name, u.email, u.password_hash IS NOT NULL AS has_password, u.last_login_at
                 FROM property_users pu JOIN users u ON u.id = pu.user_id WHERE pu.property_id = ?
                 ORDER BY FIELD(pu.role, \'owner\', \'manager\', \'front_desk\'), u.name', [$pid]);
$manage = can('team.manage');

layout_start('Team', ['zone' => 'dashboard']);
page_head('Team', $manage ? 'Invite people and choose what they can do.' : 'People who can sign in to ' . $p['name'] . '. Only owners can change the team.');
?>
<div class="grid-main">
  <section class="card">
    <ul class="people">
      <?php foreach ($members as $m): $self = (int)$m['id'] === (int)$me['id']; ?>
        <li>
          <span class="avatar"><?= h(mb_strtoupper(mb_substr($m['name'], 0, 1))) ?></span>
          <div class="grow"><b><?= h($m['name']) ?></b><?= $self ? ' <span class="muted small">(you)</span>' : '' ?><br>
            <span class="muted small"><?= h($m['email']) ?> · <?= $m['has_password'] ? ($m['last_login_at'] ? 'last in ' . h(nice_date($m['last_login_at'])) : 'never signed in') : 'invite pending' ?></span></div>
          <?php if ($manage): ?>
            <?php if (!$m['has_password']): ?><form method="post" action="/dashboard/team" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="resend"><input type="hidden" name="membership_id" value="<?= (int)$m['membership_id'] ?>"><button class="btn sm" type="submit">Send invite again</button></form><?php endif; ?>
            <form method="post" action="/dashboard/team" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="role"><input type="hidden" name="membership_id" value="<?= (int)$m['membership_id'] ?>">
              <label class="sr-only" for="r<?= (int)$m['membership_id'] ?>">Role for <?= h($m['name']) ?></label>
              <select id="r<?= (int)$m['membership_id'] ?>" name="role" data-autosubmit><?php foreach ($roles as $k => $l): ?><option value="<?= h($k) ?>"<?= $m['role'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
              <noscript><button class="btn sm">Set</button></noscript></form>
            <form method="post" action="/dashboard/team" class="inline" data-confirm="Remove <?= h($m['name']) ?> from <?= h($p['name']) ?>? They'll lose access straight away."><?= csrf_field() ?><input type="hidden" name="do" value="remove"><input type="hidden" name="membership_id" value="<?= (int)$m['membership_id'] ?>"><button class="btn sm danger" type="submit">Remove</button></form>
          <?php else: ?>
            <?= badge(ROLE_LABELS[$m['role']]) ?>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>

  <div class="stack">
    <?php if ($manage): ?>
    <section class="card">
      <h2>Invite someone</h2>
      <form method="post" action="/dashboard/team" class="form">
        <?= csrf_field() ?><input type="hidden" name="do" value="invite">
        <div class="field"><label for="i_name">Name</label><input id="i_name" name="name" required maxlength="120"></div>
        <div class="field"><label for="i_email">Email</label><input id="i_email" name="email" type="email" required></div>
        <div class="field"><label for="i_role">Role</label><select id="i_role" name="role"><?php foreach ($roles as $k => $l): ?><option value="<?= h($k) ?>"<?= $k === 'front_desk' ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
        <button class="btn pri block" type="submit">Send invite</button>
      </form>
    </section>
    <?php endif; ?>
    <section class="card">
      <h2>What each role can do</h2>
      <dl class="roles">
        <div><dt>Owner</dt><dd>Everything, including the team and payments.</dd></div>
        <div><dt>Manager</dt><dd>Settings, payments and (soon) bookings, rooms and rates. Can't change the team.</dd></div>
        <div><dt>Front desk</dt><dd>Day-to-day bookings and calendar (soon). Can't change settings, payments or the team.</dd></div>
      </dl>
    </section>
  </div>
</div>
<?php layout_end();
