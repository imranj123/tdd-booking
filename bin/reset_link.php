<?php
declare(strict_types=1);
// For someone who can't get to their email:  php bin/reset_link.php person@example.com
// Prints a password reset link (one use, 60 minutes). Only people with access to the server can run this.
// Two-step sign-in still asks for its code after the new password is set.
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/lib/bootstrap.php';
$u = row('SELECT * FROM users WHERE email = ?', [mb_strtolower(trim($argv[1] ?? ''))]);
if (!$u) {
    echo "No account uses that email. Accounts that can manage the platform:\n";
    foreach (rows('SELECT email FROM users WHERE is_super_admin = 1 ORDER BY id') as $a) echo '  ' . $a['email'] . "\n";
    exit(1);
}
log_activity('auth.password_reset_requested', ['user_id' => (int)$u['id'], 'meta' => ['via' => 'server command']]);
echo reset_link(create_password_token((int)$u['id'], 'reset')) . "\n";
