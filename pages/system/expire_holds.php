<?php
declare(strict_types=1);

// POST /_system/expire-holds with X-System-Key. Run every 5 minutes by cron (or use: php bin/expire_holds.php).
$r = expire_holds();
$sent = retry_email_queue();
$fx = refresh_exchange_rates_if_stale();
throw new Halt(200, "Expired holds: {$r['rows']} nights, {$r['bookings']} bookings\n", ['Content-Type' => 'text/plain; charset=utf-8']);
