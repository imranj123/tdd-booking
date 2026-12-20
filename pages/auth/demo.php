<?php
declare(strict_types=1);

// Public, view-only look at the dashboard with made-up data. Off until a super admin switches it on.
if (!demo_is_open()) abort(404);
$u = current_user();
if ($u && $u['is_demo']) redirect('/dashboard');
if (is_post() && !$u) {
    login_user(demo_user());
    redirect('/dashboard');
}
layout_start('Demo', ['head' => '<meta name="robots" content="noindex, nofollow">']);
?>
<div class="card narrow auth">
  <p class="eyebrow"><?= BRAND ?></p>
  <h1>Look around the demo</h1>
  <p class="muted">See the dashboard of a made-up villa: bookings, calendar, rates and reports. You can open everything, but nothing is changed.</p>
  <?php if ($u): ?><div class="flash info">You are signed in as <?= h($u['name']) ?>. Sign out first to open the demo.</div>
  <?php else: ?><form method="post" action="/demo"><?= csrf_field() ?><button class="btn pri block" type="submit">Open the demo dashboard</button></form><?php endif; ?>
  <p class="center small"><a href="/<?= h(DEMO_SLUG) ?>">See its booking page as a guest</a></p>
</div>
<?php layout_end();
