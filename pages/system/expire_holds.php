<?php
declare(strict_types=1);

// POST /_system/expire-holds with X-System-Key. Run every 5 minutes by cron (or use: php bin/expire_holds.php).
throw new Halt(200, run_frequent_jobs() . "\n", ['Content-Type' => 'text/plain; charset=utf-8']);
