<?php
declare(strict_types=1);

const TEST_SECRET = 'MzAxNTk4MTIzNDU2Nzg5MDEyMzQ1Njc4OTAx';

function save_secret_as_owner(): array
{
    $p = make_property();
    $u = make_user();
    add_member($p, $u, 'owner');
    act_as($u, $p);
    $res = http('POST', '/dashboard/settings/payments', ['merchant_id' => '1211149', 'merchant_secret' => TEST_SECRET, 'mode' => 'sandbox', 'is_enabled' => '1']);
    assert_status(302, $res);
    return [$p, $u];
}

function test_payhere_secret_is_encrypted_in_database(): void
{
    [$p] = save_secret_as_owner();
    $stored = (string)val('SELECT merchant_secret FROM property_payment_settings WHERE property_id = ?', [$p['id']]);
    assert_true(str_starts_with($stored, 'v1:'), 'encrypted format');
    assert_not_contains(TEST_SECRET, $stored, 'plain text must not be stored');
    assert_not_contains(TEST_SECRET, base64_decode(substr($stored, 3)), 'not just base64');
    assert_eq(TEST_SECRET, decrypt_secret($stored, payhere_secret_context((int)$p['id'])), 'decrypts back');
}

function test_secret_never_leaves_the_server(): void
{
    [$p] = save_secret_as_owner();
    $page = http('GET', '/dashboard/settings/payments');
    assert_not_contains(TEST_SECRET, $page['body'], 'not shown on the page');
    assert_contains('saved', $page['body']);
    $logs = implode(' ', array_column(rows('SELECT meta FROM activity_logs'), 'meta'));
    assert_not_contains(TEST_SECRET, $logs, 'not in the activity log');
}

function test_blank_secret_keeps_the_saved_one(): void
{
    [$p] = save_secret_as_owner();
    $before = val('SELECT merchant_secret FROM property_payment_settings WHERE property_id = ?', [$p['id']]);
    http('POST', '/dashboard/settings/payments', ['merchant_id' => '1211149', 'merchant_secret' => '', 'mode' => 'live', 'is_enabled' => '1']);
    $row = row('SELECT * FROM property_payment_settings WHERE property_id = ?', [$p['id']]);
    assert_eq($before, $row['merchant_secret']);
    assert_eq('live', $row['mode']);
}

function test_secret_is_bound_to_its_property_and_key(): void
{
    [$p] = save_secret_as_owner();
    $stored = (string)val('SELECT merchant_secret FROM property_payment_settings WHERE property_id = ?', [$p['id']]);
    assert_throws(fn() => decrypt_secret($stored, payhere_secret_context((int)$p['id'] + 1)), 'copied to another property → fails');
    $old = getenv('APP_KEY');
    putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
    try {
        assert_throws(fn() => decrypt_secret($stored, payhere_secret_context((int)$p['id'])), 'wrong key → fails');
    } finally {
        putenv('APP_KEY=' . $old);
    }
}

function test_cannot_enable_payments_without_credentials(): void
{
    $p = make_property();
    $u = make_user();
    add_member($p, $u, 'owner');
    act_as($u, $p);
    $res = http('POST', '/dashboard/settings/payments', ['merchant_id' => '', 'merchant_secret' => '', 'mode' => 'sandbox', 'is_enabled' => '1']);
    assert_status(200, $res);
    assert_contains('before switching payments on', $res['body']);
}
