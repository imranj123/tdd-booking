<?php
declare(strict_types=1);

function add_domain(array $p, string $domain, bool $verified = true): void
{
    insert('property_domains', ['property_id' => $p['id'], 'domain' => $domain, 'verified_at' => $verified ? now() : null, 'created_at' => now()]);
}

function test_verified_custom_domain_shows_its_property(): void
{
    $p = make_property(['name' => 'Serendib Test Villa']);
    make_property(['name' => 'Someone Else']);
    add_domain($p, 'book.serendibtest.com');
    $res = http('GET', '/', [], 'book.serendibtest.com');
    assert_status(200, $res);
    assert_contains('Serendib Test Villa', $res['body']);
    assert_not_contains('Someone Else', $res['body']);
}

function test_custom_domain_matching_ignores_case_and_port(): void
{
    $p = make_property(['name' => 'Case Villa']);
    add_domain($p, 'book.casevilla.com');
    assert_status(200, http('GET', '/', [], 'Book.CaseVilla.com:443'));
}

function test_unverified_custom_domain_is_404(): void
{
    $p = make_property();
    add_domain($p, 'book.notyet.com', false);
    assert_status(404, http('GET', '/', [], 'book.notyet.com'));
}

function test_unknown_domain_is_404(): void
{
    make_property();
    assert_status(404, http('GET', '/', [], 'random.example.org'));
}

function test_custom_domain_of_inactive_property_is_404(): void
{
    $p = make_property(['status' => 'suspended']);
    add_domain($p, 'book.suspended.com');
    assert_status(404, http('GET', '/', [], 'book.suspended.com'));
}

function test_custom_domain_never_serves_dashboard_or_admin(): void
{
    $p = make_property();
    add_domain($p, 'book.client.com');
    $u = make_user(['is_super_admin' => 1]);
    add_member($p, $u, 'owner');
    act_as($u, $p);
    assert_status(404, http('GET', '/dashboard', [], 'book.client.com'));
    assert_status(404, http('GET', '/admin', [], 'book.client.com'));
    assert_status(404, http('GET', '/login', [], 'book.client.com'));
}

function test_slug_path_on_platform_host(): void
{
    $p = make_property(['name' => 'Slug Villa', 'slug' => 'slug-villa']);
    $res = http('GET', '/slug-villa');
    assert_status(200, $res);
    assert_contains('Slug Villa', $res['body']);
    assert_status(200, http('GET', '/slug-villa/'), 'trailing slash');
}

function test_unknown_slug_is_404(): void
{
    make_property(['slug' => 'real-one']);
    assert_status(404, http('GET', '/not-a-property'));
    assert_status(404, http('GET', '/real-one/extra'));
}

function test_draft_and_suspended_slugs_are_404(): void
{
    make_property(['slug' => 'drafty', 'status' => 'draft']);
    make_property(['slug' => 'paused', 'status' => 'suspended']);
    assert_status(404, http('GET', '/drafty'));
    assert_status(404, http('GET', '/paused'));
}

function test_app_paths_are_not_treated_as_slugs(): void
{
    // Even if a row somehow had a reserved slug, /admin stays the admin.
    insert('properties', property_defaults() + ['name' => 'Bad', 'slug' => 'admin', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $res = http('GET', '/admin');
    assert_status(302, $res);
    assert_eq('/login?next=%2Fadmin', $res['location']);
    assert_eq(null, property_for_slug('admin'));
}

function test_reserved_and_invalid_slugs_are_rejected_on_create(): void
{
    $admin = make_user(['is_super_admin' => 1]);
    act_as($admin);
    $base = ['name' => 'New', 'type' => 'villa', 'status' => 'draft', 'country' => 'Sri Lanka', 'check_in_time' => '14:00', 'check_out_time' => '11:00',
        'currency' => 'LKR', 'timezone' => 'Asia/Colombo', 'vat_percent' => '0', 'service_charge_percent' => '0', 'deposit_type' => 'full'];
    foreach (['dashboard', 'Bad Slug', 'x--y'] as $slug) {
        $res = http('POST', '/admin/properties/new', $base + ['slug' => $slug]);
        assert_status(200, $res, "slug '$slug' should re-show the form");
    }
    assert_eq(0, (int)val('SELECT COUNT(*) FROM properties'));
    assert_status(302, http('POST', '/admin/properties/new', $base + ['slug' => 'good-slug']));
    assert_eq(1, (int)val('SELECT COUNT(*) FROM properties'));
}
