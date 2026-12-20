<?php
declare(strict_types=1);
// Cron (every 15 minutes):  */15 * * * * php /home/thediffe/booking-staging/bin/ical_sync.php
// Imports every active OTA calendar (Booking.com, Airbnb, ...) that wasn't read in the last 15 minutes.
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/lib/bootstrap.php';
echo date('c') . ' ' . run_ical_job() . "\n";
