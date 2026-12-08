<?php
declare(strict_types=1);

// Payment gateway keys: encrypted at rest, never shown, bound to property + gateway. Several gateways per property.

const TEST_SECRET = 'MzAxNTk4MTIzNDU2Nzg5MDEyMzQ1Njc4OTAx';
const TEST_STRIPE_SK = 'sk_test_51AbCdEfGhIjKlMnOpQrStUv';

function owner_session(): array
{
    $p = make_property();
    $u = make_user();
    add_member($p, $u, 'owner');
    act_as($u, $p);
    return [$p, $u];
}

function save_gateway(string $gateway, array $config, array $secret, array $extra = []): array
{
    return http('POST', '/dashboard/settings/payments', ['gateway' => $gateway, 'config' => $config, 'secret' => $secret, 'mode' => 'sandbox', 'is_enabled' => '1'] + $extra);
}

function gateway_row(array $p, string $provider): ?array
{
    return row('SELECT * FROM property_payment_gateways WHERE property_id = ? AND provider = ?', [$p['id'], $provider]);
}

function test_payhere_secret_is_encrypted_in_database(): void
{
    [$p] = owner_session();
    assert_status(302, save_gateway('payhere', ['merchant_id' => '1211149'], ['merchant_secret' => TEST_SECRET]));
    $row = gateway_row($p, 'payhere');
    assert_true(str_starts_with((string)$row['secrets'], 'v1:'), 'encrypted format');
    assert_not_contains(TEST_SECRET, (string)$row['secrets'], 'plain text must not be stored');
    assert_not_contains(TEST_SECRET, (string)base64_decode(substr((string)$row['secrets'], 3)), 'not just base64');
    assert_not_contains(TEST_SECRET, (string)$row['config'], 'secret not in the plain config');
    assert_eq('1211149', gateway_config($row)['merchant_id']);
    assert_eq(TEST_SECRET, gateway_secrets($row)['merchant_secret'], 'decrypts back');
}

function test_several_gateways_can_be_on_at_once(): void
{
    [$p] = owner_session();
    save_gateway('payhere', ['merchant_id' => '1211149'], ['merchant_secret' => TEST_SECRET]);
    save_gateway('stripe', ['publishable_key' => 'pk_test_51AbC'], ['secret_key' => TEST_STRIPE_SK]);
    save_gateway('bank_transfer', ['bank_name' => 'Sampath Bank', 'account_name' => 'Serendib Hills (Pvt) Ltd', 'account_number' => '0012 3456 7890'], []);
    assert_eq(3, (int)val('SELECT COUNT(*) FROM property_payment_gateways WHERE property_id = ? AND is_enabled = 1', [$p['id']]));
    $bank = gateway_row($p, 'bank_transfer');
    assert_eq(null, $bank['secrets'], 'bank transfer has no secrets');
    assert_eq('Sampath Bank', gateway_config($bank)['bank_name']);
    assert_eq(TEST_STRIPE_SK, gateway_secrets(gateway_row($p, 'stripe'))['secret_key']);
    $page = http('GET', '/dashboard/settings/payments');
    assert_contains('Switched on: <b>PayHere (test), Stripe (test), Bank transfer</b>', $page['body']);
}

function test_secrets_never_leave_the_server(): void
{
    [$p] = owner_session();
    save_gateway('payhere', ['merchant_id' => '1211149'], ['merchant_secret' => TEST_SECRET]);
    save_gateway('stripe', ['publishable_key' => 'pk_test_51AbC'], ['secret_key' => TEST_STRIPE_SK]);
    $page = http('GET', '/dashboard/settings/payments');
    assert_not_contains(TEST_SECRET, $page['body'], 'PayHere secret not shown');
    assert_not_contains(TEST_STRIPE_SK, $page['body'], 'Stripe secret not shown');
    assert_contains('saved — leave blank to keep', $page['body']);
    $logs = implode(' ', array_column(rows('SELECT meta FROM activity_logs'), 'meta'));
    assert_not_contains(TEST_SECRET, $logs, 'not in the activity log');
    assert_not_contains(TEST_STRIPE_SK, $logs, 'not in the activity log');
    act_as(make_user(['is_super_admin' => 1]));
    assert_not_contains(TEST_SECRET, http('GET', '/admin/properties/' . $p['id'])['body'], 'not on the admin page');
}

function test_blank_secret_keeps_the_saved_one_and_clear_removes_it(): void
{
    [$p] = owner_session();
    save_gateway('payhere', ['merchant_id' => '1211149'], ['merchant_secret' => TEST_SECRET]);
    http('POST', '/dashboard/settings/payments', ['gateway' => 'payhere', 'config' => ['merchant_id' => '1211149'], 'secret' => ['merchant_secret' => ''], 'mode' => 'live', 'is_enabled' => '1']);
    $row = gateway_row($p, 'payhere');
    assert_eq(TEST_SECRET, gateway_secrets($row)['merchant_secret'], 'kept');
    assert_eq('live', $row['mode']);
    http('POST', '/dashboard/settings/payments', ['gateway' => 'payhere', 'config' => ['merchant_id' => '1211149'], 'secret' => [], 'mode' => 'live', 'is_enabled' => '0', 'clear_secrets' => '1']);
    assert_eq(null, gateway_row($p, 'payhere')['secrets'], 'cleared');
}

function test_secret_is_bound_to_property_gateway_and_key(): void
{
    [$p] = owner_session();
    save_gateway('payhere', ['merchant_id' => '1211149'], ['merchant_secret' => TEST_SECRET]);
    $stored = (string)gateway_row($p, 'payhere')['secrets'];
    assert_throws(fn() => decrypt_secret($stored, gateway_secret_context((int)$p['id'] + 1, 'payhere')), 'copied to another property → fails');
    assert_throws(fn() => decrypt_secret($stored, gateway_secret_context((int)$p['id'], 'stripe')), 'copied to another gateway → fails');
    $old = getenv('APP_KEY');
    putenv('APP_KEY=base64:' . base64_encode(random_bytes(32)));
    try {
        assert_throws(fn() => decrypt_secret($stored, gateway_secret_context((int)$p['id'], 'payhere')), 'wrong key → fails');
    } finally {
        putenv('APP_KEY=' . $old);
    }
}

function test_cannot_switch_on_without_required_keys(): void
{
    owner_session();
    $res = save_gateway('payhere', ['merchant_id' => ''], ['merchant_secret' => '']);
    assert_status(200, $res);
    assert_contains('Needed before you switch PayHere on', $res['body']);
    $res = save_gateway('stripe', ['publishable_key' => 'not-a-key'], ['secret_key' => TEST_STRIPE_SK]);
    assert_contains('That doesn&#039;t look right', $res['body']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM property_payment_gateways'));
}

function test_unknown_gateway_is_rejected(): void
{
    owner_session();
    assert_status(400, save_gateway('bitcoin', [], []));
}

function test_gateway_rows_are_tenant_scoped(): void
{
    [$a] = owner_session();
    save_gateway('payhere', ['merchant_id' => '1111'], ['merchant_secret' => TEST_SECRET]);
    [$b] = owner_session();
    assert_status(302, save_gateway('payhere', ['merchant_id' => '2222'], ['merchant_secret' => 'OtherSecret123']));
    assert_eq('1111', gateway_config(gateway_row($a, 'payhere'))['merchant_id'], 'A untouched by B');
    assert_not_contains('1111', http('GET', '/dashboard/settings/payments')['body'], 'B does not see A');
}
