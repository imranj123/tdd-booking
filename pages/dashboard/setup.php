<?php
declare(strict_types=1);

// Setup guide: everything a new property needs, in order, up to asking to go live.
$p = current_property();
$uid = (int)current_user()['id'];
if (query('later') === '1') {
    $_SESSION['setup_later'][tenant_id()] = true; // until they sign in again
    redirect('/dashboard');
}
if (is_post()) {
    if (post('do') === 'skip' || post('do') === 'unskip') skip_onboarding_step($p, post('step'), post('do') === 'skip', $uid);
    elseif (post('do') === 'golive') {
        $err = request_go_live($p);
        $err ? flash($err, 'err') : flash('Sent. We will check your page and switch it on.');
    }
    redirect('/dashboard/setup');
}
$steps = onboarding_steps($p);
$missing = onboarding_missing($steps);
$needed = array_filter($steps, fn($s) => $s['required']);
$done = count($needed) - count($missing);
$next = onboarding_next($steps);
$btn = fn(string $do, string $step, string $label) => '<form method="post" action="/dashboard/setup" class="inline">' . csrf_field() . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="step" value="' . h($step) . '"><button class="btn sm ghost" type="submit">' . h($label) . '</button></form>';

layout_start('Setup guide', ['zone' => 'dashboard']);
page_head('Set up ' . $p['name'], $p['status'] === 'draft' ? 'A few steps and your booking page is ready. It stays private until you go live.' : 'Your booking page is live.',
    '<a class="btn ghost" href="/dashboard/setup?later=1">Go to the dashboard for now</a>');
$test = fn(string $k) => $k === 'test' || str_starts_with($k, 'pay_');
?>
<?php if ($next && can($steps[$next]['perm'])): $s = $steps[$next]; ?>
<section class="hero-card setup-next">
  <span class="pill">Step <?= array_search($next, array_keys($steps), true) + 1 ?> of <?= count($steps) ?><?= $s['required'] ? '' : ' · optional' ?></span>
  <h2><?= h($s['label']) ?></h2>
  <p><?= h($s['help']) ?></p>
  <div class="hero-actions"><a class="btn accent lg" href="<?= h($s['href']) ?>"<?= $test($next) ? ' target="_blank" rel="noopener"' : '' ?>><?= $test($next) ? 'Open my booking page ↗' : 'Start this step' ?></a>
    <?php if ($s['skip']): ?><?= $btn('skip', $next, $next === 'online' ? 'Later' : 'Not needed') ?><?php endif; ?></div>
  <p class="small">When you've finished, come back here: the guide ticks it off by itself.</p>
</section>
<?php endif; ?>
<section class="card">
  <div class="card-head"><h2>Get ready for bookings</h2><span class="badge <?= $missing ? '' : 'ok' ?>"><?= $done ?> of <?= count($needed) ?></span></div>
  <div class="progress" role="progressbar" aria-label="Setup progress" aria-valuemin="0" aria-valuemax="<?= count($needed) ?>" aria-valuenow="<?= $done ?>"><span style="width:<?= (int)round($done / count($needed) * 100) ?>%"></span></div>
  <ul class="setup-list">
  <?php foreach ($steps as $k => $s): $ok = $s['done'] || $s['skipped']; ?>
    <li class="<?= $ok ? 'done' : '' ?>"><span class="tick" aria-hidden="true"><?= $ok ? '✓' : '' ?></span>
      <div><b><?= h($s['label']) ?></b><?= $s['required'] ? '' : ' <span class="muted small">(optional)</span>' ?><span class="sr-only"><?= $s['done'] ? ' (done)' : ($s['skipped'] ? ' (not needed)' : ' (to do)') ?></span><br>
        <small class="muted"><?= $s['skipped'] ? ($k === 'online' ? 'You\'ll add this later.' : 'You said you don\'t need this.') : h($s['help']) ?></small></div>
      <div class="setup-do"><?php if ($s['skipped']): ?><?= $btn('unskip', $k, 'I need this') ?>
        <?php elseif (can($s['perm'])): ?><?php if (!$s['done'] && $s['skip']): ?><?= $btn('skip', $k, $k === 'online' ? 'Later' : 'Not needed') ?> <?php endif; ?><a class="btn sm<?= $s['done'] ? ' ghost' : ' pri' ?>" href="<?= h($s['href']) ?>"<?= ($test($k)) ? ' target="_blank" rel="noopener"' : '' ?>><?= $test($k) ? 'Open preview ↗' : ($s['done'] ? 'Change' : 'Open') ?></a><?php endif; ?></div></li>
  <?php endforeach; ?>
  </ul>
</section>
<?php if ($p['status'] === 'draft'): ?>
<section class="card"><h2>Go live</h2>
  <?php if ($p['golive_requested_at']): ?><p>You asked to go live on <?= h(nice_date($p['golive_requested_at'])) ?>. We will check your page and switch it on.</p>
  <?php elseif ($missing): ?><p class="muted">Still to do: <?= h(implode(', ', $missing)) ?>.</p>
  <?php else: ?><p>Everything needed is done. Test bookings are removed when your page goes live. If your payment gateway is still in test mode, switch it to live first.</p>
  <form method="post" action="/dashboard/setup"><?= csrf_field() ?><input type="hidden" name="do" value="golive"><button class="btn accent lg" type="submit">I'm ready to go live</button></form><?php endif; ?>
</section>
<?php endif;
layout_end();
