<?php
declare(strict_types=1);

// POST /_system/migrate with header X-System-Key: <SYSTEM_KEY>. Called by the deploy after each upload.
$ran = run_migrations();
throw new Halt(200, ($ran ? 'Ran: ' . implode(', ', $ran) : 'Nothing to migrate.') . "\n", ['Content-Type' => 'text/plain; charset=utf-8']);
