<?php
declare(strict_types=1);
// Cron (every 5 minutes):  */5 * * * * php /home/USER/booking-staging/bin/expire_holds.php
// Frees expired 15-minute holds and marks their unpaid bookings as expired.
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/lib/bootstrap.php';
$r = expire_holds();
$sent = retry_email_queue();
$fx = refresh_exchange_rates_if_stale();
echo date('c') . " expired holds: {$r['rows']} nights, {$r['bookings']} bookings\n";
