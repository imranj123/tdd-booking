<?php
declare(strict_types=1);
// php bin/seed.php [--admin-email=you@example.com] [--no-demo]
// Creates the super admin and the demo property. Generated passwords are printed here only, once.
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/lib/bootstrap.php';

$opts = getopt('', ['admin-email:', 'no-demo']);
$adminEmail = (string)($opts['admin-email'] ?? 'admin@thedifferencedigital.com');

seed_amenities();
$pass = seed_super_admin($adminEmail);
echo $pass ? "Super admin: $adminEmail  password: $pass\n" : "Super admin $adminEmail already exists (password unchanged).\n";

if (!isset($opts['no-demo'])) {
    $demo = seed_demo_property();
    if (!$demo) echo "Demo property already exists.\n";
    else echo 'Demo owner: ' . $demo['owner_email'] . '  password: ' . ($demo['password'] ?? '(existing user, unchanged)') . "\n";
}
echo "Save these passwords now. They are not stored anywhere in plain text.\n";
