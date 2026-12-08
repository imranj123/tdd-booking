<?php
declare(strict_types=1);
// Cron (once a night, e.g. 02:30):  30 2 * * * php /home/USER/booking-staging/bin/daily.php
// Rebuilds the report stats and creates/refreshes last month's draft statements (safe to run again).
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/lib/bootstrap.php';
echo date('c') . ' ' . run_daily_jobs() . "\n";
