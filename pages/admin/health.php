<?php
declare(strict_types=1);

$checks = health_checks();
$n = array_count_values(array_column($checks, 1)) + ['bad' => 0, 'warn' => 0];
$kind = ['ok' => ['OK', 'ok'], 'info' => ['Waiting', ''], 'warn' => ['Check', 'warn'], 'bad' => ['Problem', 'err']];
$jobKind = ['ok' => ['Running', 'ok'], 'waiting' => ['Waiting for first run', ''], 'failing' => ['Last run had an error', 'warn'], 'stopped' => ['Stopped', 'err']];
$dur = fn(int $m): string => $m < 120 ? "$m min" : ($m < 2880 ? intdiv($m, 60) . ' hours' : intdiv($m, 1440) . ' days');
$errors = rows("SELECT * FROM job_runs WHERE status = 'failed' ORDER BY id DESC LIMIT 10");
$cut = rows("SELECT * FROM job_runs WHERE status = 'running' AND started_at < ? ORDER BY id DESC LIMIT 5", [date('Y-m-d H:i:s', time() - 3600)]);

layout_start('System health', ['zone' => 'admin']);
page_head('System health', 'Scheduled jobs, emails, calendars and payments.');
if ($n['bad']): ?><div class="flash err" role="alert"><?= $n['bad'] ?> problem<?= $n['bad'] > 1 ? 's' : '' ?> to fix.</div>
<?php elseif ($n['warn']): ?><div class="flash warn" role="status"><?= $n['warn'] ?> thing<?= $n['warn'] > 1 ? 's' : '' ?> to check.</div>
<?php else: ?><div class="flash" role="status">No problems found.</div><?php endif; ?>
<section class="card">
  <h2>Scheduled jobs</h2>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Job</th><th>Now</th><th>Should run</th><th>Last good run</th><th>Last 7 days</th><th>Steady for 7 days</th></tr></thead>
    <tbody><?php foreach (JOBS as $k => $j): $s = job_status($k); ?>
      <tr><td><b><?= h($j['name']) ?></b></td><td><?= badge(...$jobKind[$s['state']]) ?></td><td><?= $j['every'] === 1440 ? 'Every night' : 'Every ' . $j['every'] . ' min' ?></td>
        <td><?= $s['last_ok'] ? h(nice_datetime($s['last_ok'])) : '—' ?></td>
        <td><?= number_format($s['runs_ok']) ?> good, <?= number_format($s['runs_failed']) ?> with errors<br><small class="muted">Longest gap: <?= h($dur($s['gap'])) ?></small></td>
        <td><?= $s['proven'] ? badge('Yes', 'ok') : badge('Not yet') ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php if ($errors || $cut): ?>
    <h3>Recent errors</h3>
    <ul class="feed">
      <?php foreach ($errors as $r): ?><li><b><?= h(JOBS[$r['job']]['name'] ?? $r['job']) ?></b> <span class="muted small"><?= h(nice_datetime($r['started_at'])) ?></span><br><span class="small"><?= h($r['summary']) ?></span></li><?php endforeach; ?>
      <?php foreach ($cut as $r): ?><li><b><?= h(JOBS[$r['job']]['name'] ?? $r['job']) ?></b> <span class="muted small"><?= h(nice_datetime($r['started_at'])) ?></span><br><span class="small">Started but never finished.</span></li><?php endforeach; ?>
    </ul>
    <p class="muted small">The full error text is in the server's error log.</p>
  <?php endif; ?>
</section>
<section class="card">
  <h2>Checks</h2>
  <div class="table-wrap"><table class="table"><tbody>
    <?php foreach ($checks as $k => [$label, $state, $text, $link]): if (str_starts_with($k, 'job_')) continue; ?>
      <tr><td><b><?= h($label) ?></b></td><td><?= badge(...$kind[$state]) ?></td><td><?= h($text) ?><?php if ($link && $state !== 'ok'): ?> <a href="<?= h($link) ?>">Open</a><?php endif; ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
</section>
<section class="card">
  <h2>Alerts</h2>
  <p>Super admins get an email when something marked "Problem" starts, then once a day until it is fixed. The jobs themselves send it, so if every job stops, no email can be sent.</p>
  <p>To cover that, ask an outside uptime monitor to check this address every 5 minutes and alert you when it doesn't answer with status 200:</p>
  <div class="copy-row"><input type="text" value="<?= h(app_url('/_system/health')) ?>" aria-label="Health address" readonly><button type="button" class="btn sm" data-copy>Copy</button></div>
  <details class="add-box"><summary>Cron lines for cPanel</summary>
    <p class="muted small">The path to PHP can differ between servers.</p>
    <?php foreach (JOBS as $j): ?><p><code><?= h($j['cron'] . ' php ' . APP_ROOT . '/' . $j['file']) ?></code></p><?php endforeach; ?>
  </details>
</section>
<?php layout_end();
