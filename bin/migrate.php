<?php
declare(strict_types=1);
// php bin/migrate.php          run pending migrations
// php bin/migrate.php --fresh  drop every table first (never in production)
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/lib/bootstrap.php';
if (in_array('--fresh', $argv, true)) { drop_all_tables(); echo "Dropped all tables.\n"; }
$ran = run_migrations();
echo $ran ? 'Ran: ' . implode(', ', $ran) . PHP_EOL : "Nothing to migrate.\n";
