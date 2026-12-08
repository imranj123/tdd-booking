<?php
declare(strict_types=1);

// POST /_system/daily with X-System-Key (same as bin/daily.php).
throw new Halt(200, run_daily_jobs() . "\n", ['Content-Type' => 'text/plain; charset=utf-8']);
