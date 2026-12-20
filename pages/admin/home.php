<?php
declare(strict_types=1);

$stats = [
    ['Properties', (int)val('SELECT COUNT(*) FROM properties WHERE is_demo = 0'), '/admin/properties'],
    ['Active properties', (int)val("SELECT COUNT(*) FROM properties WHERE status = 'active' AND is_demo = 0"), '/admin/properties?status=active'],
    ['Total users', (int)val('SELECT COUNT(*) FROM users WHERE is_demo = 0'), null],
    ['Domains waiting', (int)val('SELECT COUNT(*) FROM property_domains WHERE verified_at IS NULL'), '/admin/domains'],
];
$recent = rows('SELECT a.*, u.name AS user_name, p.name AS property_name FROM activity_logs a
                LEFT JOIN users u ON u.id = a.user_id LEFT JOIN properties p ON p.id = a.property_id
                ORDER BY a.id DESC LIMIT 10');

$problems = array_filter(health_critical(), fn($c) => $c[1] === 'bad');

layout_start('Admin', ['zone' => 'admin']);
?>
<?php if (env('MAIL_DRIVER', 'log') === 'log'): ?><div class="flash warn" role="status"><strong>Emails are not being sent.</strong> The mail setting on this server only writes them to a file, even though they show as "Sent".</div><?php endif; ?>
<?php if ($problems): ?><div class="flash err" role="alert"><strong>The system needs attention:</strong> <?= h(implode(', ', array_column($problems, 0))) ?>. <a href="/admin/health">Open system health</a></div><?php endif; ?>
<section class="hero-card">
  <span class="pill live-dot">Super admin</span>
  <h1>Booking Overview</h1>
  <p>Every property, plan and domain on <?= BRAND ?> in one place.</p>
  <div class="hero-actions"><a class="btn pri" href="/admin/properties/new">New property</a><a class="btn" href="/admin/properties">All properties</a></div>
</section>
<div class="stats">
  <?php foreach ($stats as [$label, $n, $href]): ?>
    <<?= $href ? 'a href="' . h($href) . '"' : 'div' ?> class="stat card"><span class="stat-n"><?= number_format($n) ?></span><span class="stat-l"><?= h($label) ?></span></<?= $href ? 'a' : 'div' ?>>
  <?php endforeach; ?>
</div>
<section class="card">
  <div class="card-head"><h2>Recent activity</h2><a href="/admin/activity" class="small">See all</a></div>
  <?php if (!$recent): ?><p class="muted">Nothing yet.</p><?php else: ?>
  <ul class="feed">
    <?php foreach ($recent as $a): ?>
      <li><b><?= h($a['action']) ?></b> <span class="muted">· <?= h($a['user_name'] ?? 'system') ?><?= $a['property_name'] ? ' · ' . h($a['property_name']) : '' ?> · <?= h(nice_datetime($a['created_at'])) ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php layout_end();
