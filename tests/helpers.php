<?php
declare(strict_types=1);

// Wipes every table (except migrations) and per-request state between tests.
function reset_state(): void
{
    db()->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (rows("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'migrations'") as $r) db()->exec('TRUNCATE TABLE `' . $r['t'] . '`');
    db()->exec('SET FOREIGN_KEY_CHECKS = 1');
    $_SESSION = [];
    $_COOKIE = [];
    $GLOBALS['__ctx'] = [];
    $GLOBALS['__mail'] = [];
    unset($GLOBALS['__tr_cache'], $GLOBALS['__fx_rates'], $GLOBALS['__display_cur'], $GLOBALS['__http_fake'], $GLOBALS['__raw_body']);
    $GLOBALS['__analytics'] = [];
    set_lang('en');
}

/* ---------- Factories ---------- */

function make_property(array $o = []): array
{
    static $n = 0;
    $n++;
    $id = insert('properties', array_merge(property_defaults(), [
        'name' => "Property $n", 'slug' => "property-$n", 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ], $o));
    return row('SELECT * FROM properties WHERE id = ?', [$id]);
}

function make_user(array $o = [], string $password = 'correct-horse-battery'): array
{
    static $n = 0;
    $n++;
    $id = insert('users', array_merge(['name' => "User $n", 'email' => "user$n@example.com", 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'created_at' => now(), 'updated_at' => now()], $o));
    return row('SELECT * FROM users WHERE id = ?', [$id]);
}

function add_member(array $property, array $user, string $role): int
{
    return insert('property_users', ['property_id' => $property['id'], 'user_id' => $user['id'], 'role' => $role, 'created_at' => now()]);
}

function make_room_type(array $property, string $name = 'Room'): int
{
    return insert('room_types', ['property_id' => $property['id'], 'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)) . '-' . random_token(3), 'base_rate' => '10000.00', 'created_at' => now(), 'updated_at' => now()]);
}

/* ---------- Requests ---------- */

// Signs a user in (optionally with a selected property) without going through the login form.
function act_as(?array $user, ?array $property = null): void
{
    $_SESSION = [];
    if ($user) {
        $user = row('SELECT * FROM users WHERE id = ?', [$user['id']]);
        $_SESSION['uid'] = (int)$user['id'];
        $_SESSION['pwv'] = pw_fingerprint($user);
    }
    if ($property) $_SESSION['property_id'] = (int)$property['id'];
}

// Runs a request through the real router. POSTs get a valid CSRF token unless $data['_token'] is set.
function http(string $method, string $uri, array $data = [], string $host = 'booking.test', array $headers = []): array
{
    $method = strtoupper($method);
    if ($method === 'POST' && !array_key_exists('_token', $data)) $data['_token'] = csrf_token();
    $_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'HTTP_HOST' => $host, 'REMOTE_ADDR' => '203.0.113.7', 'CONTENT_LENGTH' => '0']);
    foreach ($headers as $k => $v) $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
    parse_str((string)parse_url($uri, PHP_URL_QUERY), $get);
    $_SERVER['QUERY_STRING'] = (string)parse_url($uri, PHP_URL_QUERY);
    $_GET = $get;
    $_POST = $method === 'POST' ? $data : [];
    $_FILES = [];
    [$status, $hdrs, $body] = dispatch();
    foreach ($headers as $k => $v) unset($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $k))]);
    return ['status' => $status, 'headers' => $hdrs, 'body' => $body, 'location' => $hdrs['Location'] ?? null];
}

/* ---------- Assertions ---------- */

function fail_test(string $msg): never { throw new RuntimeException($msg); }
function assert_true($v, string $msg = 'Expected true'): void { if ($v !== true) fail_test($msg); }
function assert_false($v, string $msg = 'Expected false'): void { if ($v !== false) fail_test($msg); }
function assert_eq($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) fail_test(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}
function assert_status(int $expected, array $res, string $msg = ''): void
{
    if ($res['status'] !== $expected) fail_test(($msg ? "$msg: " : '') . "expected HTTP $expected, got {$res['status']}" . ($res['location'] ? " → {$res['location']}" : ''));
}
function assert_contains(string $needle, string $hay, string $msg = ''): void
{
    if (!str_contains($hay, $needle)) fail_test(($msg ? "$msg: " : '') . "expected to find '$needle'");
}
function assert_not_contains(string $needle, string $hay, string $msg = ''): void
{
    if (str_contains($hay, $needle)) fail_test(($msg ? "$msg: " : '') . "did not expect to find '$needle'");
}
function assert_throws(callable $fn, string $msg = 'Expected an exception'): void
{
    try { $fn(); } catch (Throwable) { return; }
    fail_test($msg);
}

/* ---------- Inventory factories (Session 2) ---------- */

function make_unit(array $property, int $roomTypeId, string $name = '', string $status = 'active'): int
{
    static $n = 0;
    $n++;
    return insert('units', ['property_id' => $property['id'], 'room_type_id' => $roomTypeId, 'name' => $name ?: "Unit $n", 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
}

function make_season(array $property, ?int $roomTypeId, string $start, string $end, string $rate, ?string $weekend = null, int $min = 1, string $name = 'Season'): int
{
    return insert('rate_seasons', ['property_id' => $property['id'], 'room_type_id' => $roomTypeId, 'name' => $name, 'start_date' => $start, 'end_date' => $end,
        'nightly_rate' => $rate, 'weekend_rate' => $weekend, 'min_nights' => $min, 'created_at' => now(), 'updated_at' => now()]);
}

// A booking on one unit with its nights marked 'booked' (or 'booking_hold' with $holdExpires).
function make_booking(array $property, int $roomTypeId, int $unitId, string $in, string $out, string $status = 'confirmed', ?string $holdExpires = null): int
{
    static $n = 0;
    $n++;
    $nights = date_range($in, $out);
    $bid = insert('bookings', ['property_id' => $property['id'], 'reference' => 'TST-' . $n . '-' . random_token(3), 'status' => $status, 'check_in' => $in, 'check_out' => $out,
        'nights' => count($nights), 'adults' => 2, 'guest_name' => "Guest $n", 'guest_email' => "guest$n@example.com", 'guest_phone' => '+94770000000',
        'created_at' => now(), 'updated_at' => now()]);
    insert('booking_rooms', ['property_id' => $property['id'], 'booking_id' => $bid, 'room_type_id' => $roomTypeId, 'unit_id' => $unitId, 'nightly_rates' => '{}', 'created_at' => now()]);
    foreach ($nights as $d) insert('availability_blocks', ['property_id' => $property['id'], 'unit_id' => $unitId, 'date' => $d, 'reason' => $holdExpires ? 'booking_hold' : 'booked',
        'booking_id' => $bid, 'hold_expires_at' => $holdExpires, 'created_at' => now()]);
    return $bid;
}

function owner_of(array $property): array
{
    $u = make_user();
    add_member($property, $u, 'owner');
    return $u;
}
