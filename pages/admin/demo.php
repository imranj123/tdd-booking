<?php
declare(strict_types=1);

// Super admin: the public demo.
if (is_post()) {
    $p = demo_property();
    try {
        if (post('do') === 'create') {
            $new = create_demo_property();
            if (!$p) log_activity('demo.created', ['property_id' => (int)$new['id']]);
            flash('The demo is ready. Nobody can open it until you switch the link on.');
        } elseif (post('do') === 'reset' && $p) {
            reset_demo_property((int)$p['id']);
            flash('The demo is back to its sample bookings.');
        } elseif (post('do') === 'link' && $p) {
            set_platform_setting('demo_open', post('open') === '1' ? '1' : '0');
            log_activity('platform.setting_changed', ['meta' => ['demo_open' => post('open') === '1']]);
            flash(post('open') === '1' ? 'The demo link is on.' : 'The demo link is off.');
        }
    } catch (RuntimeException $e) {
        error_log('[tdd-booking] demo: ' . $e->getMessage());
        flash($e instanceof PDOException ? 'That didn\'t work. Details are in the server error log.' : $e->getMessage(), 'err');
    }
    redirect('/admin/demo');
}
$p = demo_property();
$open = demo_is_open();
$last = $p ? val("SELECT MAX(created_at) FROM activity_logs WHERE action = 'demo.reset' AND property_id = ?", [$p['id']]) : null;
$btn = fn(string $do, string $label, string $cls = '', string $extra = '') => '<form method="post" action="/admin/demo" class="inline">' . csrf_field() . '<input type="hidden" name="do" value="' . $do . '">' . $extra . '<button class="btn ' . $cls . '" type="submit">' . h($label) . '</button></form>';

layout_start('Demo', ['zone' => 'admin']);
page_head('Demo', 'A made-up property that anyone with the link can look around.');
?>
<section class="card">
<?php if (!$p): ?><p>There is no demo yet. Creating one adds a made-up villa with sample bookings.</p><?= $btn('create', 'Create the demo', 'pri') ?>
<?php else: ?>
  <dl class="facts">
    <div><dt>Dashboard demo</dt><dd><?= $open ? '<a href="/demo" target="_blank" rel="noopener">' . h(app_url('/demo')) . '</a>' : badge('Link is off') ?></dd></div>
    <div><dt>Booking page</dt><dd><a href="/<?= h($p['slug']) ?>" target="_blank" rel="noopener"><?= h(app_url('/' . $p['slug'])) ?></a></dd></div>
    <div><dt>Last reset</dt><dd><?= h(nice_datetime($last)) ?: '—' ?></dd></div>
  </dl>
  <div class="form-actions"><?= $btn('link', $open ? 'Switch the link off' : 'Switch the link on', 'pri', '<input type="hidden" name="open" value="' . ($open ? '0' : '1') . '">') ?> <?= $btn('reset', 'Reset now', 'ghost') ?></div>
<?php endif; ?>
  <p class="muted small">Visitors can look but not change anything. The demo takes no online payments, sends no emails, stays out of search engines and is not counted in your totals. It goes back to its sample bookings every night.</p>
</section>
<?php layout_end();
