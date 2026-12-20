<?php
declare(strict_types=1);
// Cron (every 5 minutes):  */5 * * * * php /home/USER/booking-staging/bin/expire_holds.php
// Finishes interrupted payments, frees expired holds and unanswered requests, retries emails, refreshes stale exchange rates.
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/lib/bootstrap.php';
echo date('c') . ' ' . run_frequent_jobs() . "\n";
