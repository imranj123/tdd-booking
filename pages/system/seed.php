<?php
declare(strict_types=1);

// POST /_system/seed with header X-System-Key: <SYSTEM_KEY>, form fields admin_email and demo=1.
// Run once by hand from a terminal; the generated passwords are only ever in this response.
$adminEmail = mb_strtolower(post('admin_email'));
if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) throw new Halt(422, "admin_email is required.\n", ['Content-Type' => 'text/plain']);

run_migrations();
seed_amenities();
$out = [];
$pass = seed_super_admin($adminEmail);
$out[] = $pass ? "Super admin: $adminEmail  password: $pass" : "Super admin $adminEmail already exists (password unchanged).";
if (post('demo') === '1') {
    if (is_production()) $out[] = 'Demo property skipped: this is production.';
    else {
        $demo = seed_demo_property();
        $out[] = $demo ? 'Demo owner: ' . $demo['owner_email'] . '  password: ' . ($demo['password'] ?? '(existing user, unchanged)') : 'Demo property already exists.';
    }
}
log_activity('system.seeded', ['user_id' => null, 'meta' => ['admin_email' => $adminEmail, 'demo' => post('demo') === '1']]);
throw new Halt(200, implode("\n", $out) . "\n", ['Content-Type' => 'text/plain; charset=utf-8']);
