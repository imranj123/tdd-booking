<?php
declare(strict_types=1);

// Someone lost their phone and their recovery codes:  php bin/two_step_off.php person@example.com
// Check that it is really them first. They can then sign in with only their password.
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/lib/bootstrap.php';
$u = row('SELECT * FROM users WHERE email = ?', [mb_strtolower(trim($argv[1] ?? ''))]);
if (!$u || !two_step_on($u)) { echo "No account with that email uses two-step sign-in.\n"; exit(1); }
disable_two_step($u);
echo "Two-step sign-in is off for that account.\n";
