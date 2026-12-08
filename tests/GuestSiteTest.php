<?php
declare(strict_types=1);

// Session 7: languages, display currencies, SEO (canonical, hreflang, sitemap, robots, noindex, JSON-LD), analytics, media.

function s7_fixture(array $o = []): array
{
    $p = make_property(['slug' => 'lake-house', 'name' => 'Lake House', 'code' => 'LKH', 'description' => 'A quiet house by the lake.', 'email' => 'stay@lake.test',
        'latitude' => '6.8667000', 'longitude' => '81.0466000', 'city' => 'Ella'] + $o);
    $rt = make_room_type($p, 'Lake Room');
    q("UPDATE room_types SET slug = 'lake-room', description = 'Big windows over the water.' WHERE id = ?", [$rt]);
    make_unit($p, $rt, 'L1');
    return [row('SELECT * FROM properties WHERE id = ?', [$p['id']]), $rt];
}

function s7_q(int $from = 12, int $nights = 2): array
{
    return ['check_in' => date('Y-m-d', strtotime("+$from days")), 'check_out' => date('Y-m-d', strtotime('+' . ($from + $nights) . ' days')), 'adults' => '2', 'children' => '0'];
}

function s7_guest(): array
{
    return ['name' => 'Jonas Weber', 'email' => 'jonas@example.de', 'dial' => '49', 'phone' => '1512 3456789', 'country' => 'Germany', 'special_requests' => '', 'accept' => '1'];
}

function s7_rates(): void
{
    foreach (['LKR' => '300', 'EUR' => '0.9', 'GBP' => '0.8'] as $c => $r) insert('exchange_rates', ['base' => 'USD', 'quote' => $c, 'rate' => $r, 'fetched_at' => now()]);
    unset($GLOBALS['__fx_rates']);
}

/* ---------- Languages ---------- */

function test_ui_translation_falls_back_to_english(): void
{
    set_lang('de');
    assert_eq('Anreise', t('Check-in'));
    assert_eq('Something new', t('Something new'));
    assert_eq('3 Nächte', tn(3, '{n} night', '{n} nights'));
    set_lang('xx');
    assert_eq('en', lang());
    set_lang('en');
}

function test_every_translation_keeps_its_placeholders(): void
{
    foreach (['de', 'fr', 'ru', 'zh'] as $l) {
        $map = require dirname(__DIR__) . "/lang/$l.php";
        assert_true(count($map) > 250, "$l is incomplete");
        foreach ($map as $en => $tr) {
            preg_match_all('/\{\w+\}/', $en, $a);
            preg_match_all('/\{\w+\}/', $tr, $b);
            $x = $a[0]; $y = $b[0]; sort($x); sort($y);
            assert_eq($x, $y, "$l: placeholders differ for \"$en\"");
        }
    }
}

function test_language_detection_order(): void
{
    [$p] = s7_fixture(['languages' => 'en,de,fr']);
    assert_eq('fr', resolve_lang($p, ['lang' => 'fr'], [LANG_COOKIE => 'de'], 'de-DE'));
    assert_eq('de', resolve_lang($p, [], [LANG_COOKIE => 'de'], 'fr'));
    assert_eq('fr', resolve_lang($p, [], [], 'fr-CH,fr;q=0.9,en;q=0.8'));
    assert_eq('en', resolve_lang($p, ['lang' => 'ru'], [], 'zh-CN'));   // not offered by this property
}

function test_property_content_translation_with_fallback(): void
{
    [$p, $rt] = s7_fixture();
    save_translation((int)$p['id'], 'property', (int)$p['id'], 'description', 'de', 'Ein ruhiges Haus am See.');
    save_translation((int)$p['id'], 'room_type', $rt, 'name', 'de', 'Seezimmer');
    set_lang('de');
    assert_eq('Ein ruhiges Haus am See.', tr((int)$p['id'], 'property', (int)$p['id'], 'description', $p['description']));
    set_lang('fr');
    assert_eq('A quiet house by the lake.', tr((int)$p['id'], 'property', (int)$p['id'], 'description', $p['description']));
    set_lang('en');
    $body = http('GET', '/lake-house?lang=de')['body'];
    assert_contains('<html lang="de">', $body);
    assert_contains('Verfügbarkeit prüfen', $body);
    assert_contains('Ein ruhiges Haus am See.', $body);
    assert_contains('Seezimmer', $body);
    $body = http('GET', '/lake-house', [], 'booking.test', ['Accept-Language' => 'fr-FR,fr;q=0.9'])['body'];
    assert_contains('Voir les disponibilités', $body);
    assert_contains('A quiet house by the lake.', $body);   // no French text → English
    save_translation((int)$p['id'], 'property', (int)$p['id'], 'description', 'de', '');
    assert_eq(0, (int)val('SELECT COUNT(*) FROM translations WHERE field = ?', ['description']));
}

function test_guest_email_uses_booking_language_and_owner_email_stays_english(): void
{
    [$p, $rt] = s7_fixture(['auto_confirm_pay_at_property' => 1]);
    insert('property_payment_gateways', ['property_id' => $p['id'], 'provider' => 'pay_at_property', 'config' => '{}', 'mode' => 'live', 'is_enabled' => 1, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $q = s7_q();
    $res = http('POST', '/lake-house/details?' . http_build_query($q + ['qty' => [$rt => '1'], 'lang' => 'de']), s7_guest());
    assert_status(302, $res);
    $b = row('SELECT * FROM bookings');
    assert_eq('de', $b['lang']);
    http('POST', '/lake-house/review/' . $b['manage_token'], ['gateway' => 'pay_at_property']);
    assert_eq('confirmed', val('SELECT status FROM bookings WHERE id = ?', [$b['id']]));
    $guest = row("SELECT * FROM email_log WHERE template = 'guest_confirmation'");
    assert_contains('Ihre Buchung ist bestätigt', $guest['subject']);
    assert_contains('Buchungsnummer', $guest['html']);
    assert_contains('?lang=de', $guest['html']);
    $owner = row("SELECT * FROM email_log WHERE template LIKE 'owner_%'");
    assert_contains('New booking', $owner['subject']);
    assert_not_contains('Buchung', $owner['html']);
}

/* ---------- Currency ---------- */

function test_display_currency_is_approximate_and_charge_stays_in_property_currency(): void
{
    [$p, $rt] = s7_fixture();
    s7_rates();
    assert_eq('USD 100.00', fx_display('30000.00', 'LKR', 'USD'));
    assert_eq('EUR 90.00', fx_display('30000.00', 'LKR', 'EUR'));
    assert_eq(null, fx_display('30000.00', 'LKR', 'CNY'));                 // no rate yet → nothing shown
    assert_eq('GBP', resolve_currency($p, [], [], 'en-GB,en;q=0.9'));
    assert_eq('EUR', resolve_currency($p, [], [], 'de', 'de'));
    assert_eq('LKR', resolve_currency($p, ['cur' => 'XYZ']));
    $q = s7_q();
    $body = http('GET', '/lake-house?' . http_build_query($q + ['cur' => 'USD']))['body'];
    assert_contains('LKR 20,000.00', $body);
    assert_contains('≈ USD 66.67', $body);
    http('POST', '/lake-house/details?' . http_build_query($q + ['qty' => [$rt => '1'], 'cur' => 'USD']), s7_guest());
    $b = row('SELECT * FROM bookings');
    assert_eq('LKR', $b['currency']);
    assert_eq('20000.00', $b['total']);
    $body = http('GET', '/lake-house/review/' . $b['manage_token'] . '?cur=USD')['body'];
    assert_contains("You'll be charged LKR 20,000.00", str_replace('&#039;', "'", $body));
}

function test_exchange_rate_refresh_keeps_last_rates_on_failure(): void
{
    $GLOBALS['__http_fake'] = fn() => ['status' => 200, 'body' => e_json(['result' => 'success', 'rates' => ['USD' => 1, 'LKR' => 299.5, 'EUR' => 0.91, 'XXX' => 5]])];
    assert_eq(3, refresh_exchange_rates());
    assert_eq('299.50000000', val("SELECT rate FROM exchange_rates WHERE quote = 'LKR'"));
    $GLOBALS['__http_fake'] = fn() => ['status' => 500, 'body' => 'down'];
    assert_eq(0, refresh_exchange_rates());
    assert_eq('299.50000000', val("SELECT rate FROM exchange_rates WHERE quote = 'LKR'"));
    unset($GLOBALS['__http_fake']);
}

/* ---------- SEO ---------- */

function test_canonical_and_hreflang_on_slug_url(): void
{
    s7_fixture(['languages' => 'en,de']);
    $body = http('GET', '/lake-house?lang=de')['body'];
    assert_contains('<link rel="canonical" href="https://booking.test/lake-house?lang=de">', $body);
    assert_contains('<link rel="alternate" hreflang="en" href="https://booking.test/lake-house">', $body);
    assert_contains('<link rel="alternate" hreflang="de" href="https://booking.test/lake-house?lang=de">', $body);
    assert_contains('hreflang="x-default" href="https://booking.test/lake-house"', $body);
    assert_not_contains('hreflang="fr"', $body);
    assert_not_contains('noindex', $body);
}

function test_custom_domain_is_canonical_even_on_the_slug_url(): void
{
    [$p] = s7_fixture();
    insert('property_domains', ['property_id' => $p['id'], 'domain' => 'book.lakehouse.lk', 'verified_at' => now(), 'created_at' => now()]);
    foreach ([['/lake-house', 'booking.test'], ['/', 'book.lakehouse.lk']] as [$path, $host]) {
        $body = http('GET', $path, [], $host)['body'];
        assert_contains('<link rel="canonical" href="https://book.lakehouse.lk/">', $body, $host);
        assert_contains('hreflang="zh-Hans" href="https://book.lakehouse.lk/?lang=zh"', $body, $host);
    }
    $room = http('GET', '/rooms/lake-room', [], 'book.lakehouse.lk')['body'];
    assert_contains('<link rel="canonical" href="https://book.lakehouse.lk/rooms/lake-room">', $room);
}

function test_sitemap_and_robots_per_domain(): void
{
    [$p] = s7_fixture(['languages' => 'en,de']);
    $res = http('GET', '/lake-house/sitemap.xml');
    assert_status(200, $res);
    assert_eq('application/xml; charset=utf-8', $res['headers']['Content-Type']);
    assert_contains('<loc>https://booking.test/lake-house</loc>', $res['body']);
    assert_contains('<loc>https://booking.test/lake-house/rooms/lake-room?lang=de</loc>', $res['body']);
    assert_contains('Sitemap: https://booking.test/lake-house/sitemap.xml', http('GET', '/robots.txt')['body']);
    assert_contains('Disallow: /lake-house/review/', http('GET', '/robots.txt')['body']);

    insert('property_domains', ['property_id' => $p['id'], 'domain' => 'book.lakehouse.lk', 'verified_at' => now(), 'created_at' => now()]);
    $xml = http('GET', '/sitemap.xml', [], 'book.lakehouse.lk')['body'];
    assert_contains('<loc>https://book.lakehouse.lk/</loc>', $xml);
    assert_contains('<loc>https://book.lakehouse.lk/rooms/lake-room</loc>', $xml);
    assert_not_contains('booking.test', $xml);
    $robots = http('GET', '/robots.txt', [], 'book.lakehouse.lk')['body'];
    assert_contains('Sitemap: https://book.lakehouse.lk/sitemap.xml', $robots);
    assert_contains('Disallow: /details', $robots);
    assert_not_contains('lake-house/sitemap.xml', http('GET', '/robots.txt')['body']);   // the domain is canonical now
    q("UPDATE properties SET status = 'draft' WHERE id = ?", [$p['id']]);
    assert_status(404, http('GET', '/sitemap.xml', [], 'book.lakehouse.lk'));
}

function test_noindex_on_search_results_checkout_and_manage_pages(): void
{
    [$p, $rt] = s7_fixture();
    $q = s7_q();
    $robots = '<meta name="robots" content="noindex, nofollow">';
    $res = http('GET', '/lake-house?' . http_build_query($q));
    assert_contains($robots, $res['body']);
    assert_eq('noindex, nofollow', $res['headers']['X-Robots-Tag'] ?? null);
    assert_contains($robots, http('GET', '/lake-house/details?' . http_build_query($q + ['qty' => [$rt => '1']]))['body']);
    http('POST', '/lake-house/details?' . http_build_query($q + ['qty' => [$rt => '1']]), s7_guest());
    $token = val('SELECT manage_token FROM bookings');
    assert_contains($robots, http('GET', "/lake-house/review/$token")['body']);
    assert_contains($robots, http('GET', "/lake-house/manage/$token")['body']);
    assert_not_contains($robots, http('GET', '/lake-house')['body']);
    assert_not_contains($robots, http('GET', '/lake-house/rooms/lake-room')['body']);
}

function test_landing_and_room_pages_have_structured_data(): void
{
    [$p, $rt] = s7_fixture();
    $body = http('GET', '/lake-house')['body'];
    assert_contains('"@type":"LodgingBusiness"', $body);
    assert_contains('"latitude":6.8667', $body);
    assert_contains('"priceRange":"LKR 10,000.00"', $body);
    assert_contains('<meta property="og:title"', $body);
    assert_contains('href="/lake-house/rooms/lake-room"', $body);
    $room = http('GET', '/lake-house/rooms/lake-room');
    assert_status(200, $room);
    assert_contains('"@type":"HotelRoom"', $room['body']);
    assert_contains('"@type":"Offer"', $room['body']);
    assert_contains('"priceCurrency":"LKR"', $room['body']);
    assert_contains('Big windows over the water.', $room['body']);
    assert_status(404, http('GET', '/lake-house/rooms/nope'));
    $other = make_property(['slug' => 'other-house']);
    assert_status(404, http('GET', '/other-house/rooms/lake-room'));   // a room of another property
}

/* ---------- Analytics ---------- */

function test_purchase_event_fires_once_per_confirmed_booking(): void
{
    [$p, $rt] = s7_fixture(['ga4_id' => 'G-TEST1234', 'meta_pixel_id' => '1234567890']);
    $q = s7_q();
    assert_contains('gtag("event","begin_checkout"', http('GET', '/lake-house/details?' . http_build_query($q + ['qty' => [$rt => '1']]))['body']);
    http('POST', '/lake-house/details?' . http_build_query($q + ['qty' => [$rt => '1']]), s7_guest());
    $b = row('SELECT * FROM bookings');
    $review = http('GET', '/lake-house/review/' . $b['manage_token'])['body'];
    assert_contains('gtag("event","add_payment_info"', $review);
    assert_not_contains('"purchase"', http('GET', '/lake-house/manage/' . $b['manage_token'])['body']);   // not confirmed yet
    confirm_booking(reload_booking($b), ['method' => 'manual']);
    $first = http('GET', '/lake-house/manage/' . $b['manage_token'])['body'];
    assert_contains('gtag("event","purchase",{"transaction_id":"' . $b['reference'] . '"', $first);
    assert_contains('"currency":"LKR"', $first);
    assert_contains('fbq("track","Purchase",{"value":20000', $first);
    assert_not_contains('"purchase"', http('GET', '/lake-house/manage/' . $b['manage_token'])['body']);
    assert_not_contains('"purchase"', http('GET', '/lake-house/payment/' . $b['manage_token'])['body']);
}

function test_no_analytics_without_valid_ids(): void
{
    s7_fixture(['ga4_id' => 'UA-123', 'meta_pixel_id' => 'abc']);
    $body = http('GET', '/lake-house')['body'];
    assert_not_contains('googletagmanager', $body);
    assert_not_contains('fbq(', $body);
}

/* ---------- Dashboard ---------- */

function test_website_settings_and_translations_dashboard(): void
{
    [$p, $rt] = s7_fixture();
    act_as(owner_of($p), $p);
    assert_status(200, http('GET', '/dashboard/settings/website'));
    $res = http('POST', '/dashboard/settings/website', ['languages' => ['de'], 'display_currencies' => ['USD', 'EUR'], 'seo_title' => 'Lake House Ella', 'ga4_id' => 'g-abc12345', 'meta_pixel_id' => '', 'video_url' => 'https://youtu.be/dQw4w9WgXcQ', 'seo_description' => '']);
    assert_status(302, $res);
    $p2 = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    assert_eq('en,de', $p2['languages']);
    assert_eq('USD,EUR', $p2['display_currencies']);
    assert_eq('G-ABC12345', $p2['ga4_id']);
    assert_contains('youtube-nocookie.com/embed/dQw4w9WgXcQ', http('GET', '/lake-house')['body']);
    act_as(owner_of($p), $p);
    assert_contains('GA4 measurement ID looks like', http('POST', '/dashboard/settings/website', ['ga4_id' => 'UA-1', 'video_url' => '', 'seo_title' => '', 'seo_description' => '', 'meta_pixel_id' => ''])['body']);

    assert_contains('Big windows over the water.', http('GET', '/dashboard/settings/translations?lang=de')['body']);
    $res = http('POST', '/dashboard/settings/translations?lang=de', ['do' => 'save', 'tr' => ["room_type:$rt:description" => 'Große Fenster zum Wasser.']]);
    assert_status(302, $res);
    assert_eq('Große Fenster zum Wasser.', val("SELECT text FROM translations WHERE entity_type = 'room_type' AND entity_id = ? AND lang = 'de'", [$rt]));

    putenv('OPENAI_API_KEY=test-key');
    $GLOBALS['__http_fake'] = function ($m, $url, $body) {
        $in = json_decode(json_decode($body, true)['messages'][1]['content'], true);
        return ['status' => 200, 'body' => e_json(['choices' => [['message' => ['content' => e_json(array_map(fn($s) => 'DE: ' . $s, $in))]]]])];
    };
    $body = http('POST', '/dashboard/settings/translations?lang=de', ['do' => 'auto', 'tr' => []])['body'];
    putenv('OPENAI_API_KEY');
    unset($GLOBALS['__http_fake']);
    assert_contains('DE: A quiet house by the lake.', $body);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM translations'));   // auto-translate never saves by itself
}

function test_translations_are_isolated_between_properties(): void
{
    [$a, $rtA] = s7_fixture();
    $b = make_property(['slug' => 'b-place', 'languages' => 'en,de']);
    act_as(owner_of($b), $b);
    assert_not_contains('Big windows', http('GET', '/dashboard/settings/translations?lang=de')['body']);
    http('POST', '/dashboard/settings/translations?lang=de', ['do' => 'save', 'tr' => ["room_type:$rtA:name" => 'Hacked', "property:{$a['id']}:description" => 'Hacked']]);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM translations'));
    assert_status(403, (function () use ($b) { $u = make_user(); add_member($b, $u, 'front_desk'); act_as($u, $b); return http('GET', '/dashboard/settings/translations'); })());
}

/* ---------- Media ---------- */

function test_video_links_photo_limits_and_categories(): void
{
    assert_eq('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', video_embed_url('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10'));
    assert_eq('https://player.vimeo.com/video/76979871?dnt=1', video_embed_url('https://vimeo.com/76979871'));
    assert_eq(null, video_embed_url('https://evil.example/watch?v=dQw4w9WgXcQ'));
    assert_eq(40, photo_limit('room_type_photos'));
    assert_eq(80, photo_limit('property_photos'));
    [$p] = s7_fixture();
    $id = insert('property_photos', ['property_id' => $p['id'], 'path' => 'photos/p' . $p['id'] . '/abc-lg.webp', 'thumb_path' => 'photos/p' . $p['id'] . '/abc-th.webp', 'sort_order' => 0, 'created_at' => now()]);
    insert('property_photos', ['property_id' => $p['id'], 'path' => 'photos/p' . $p['id'] . '/def-lg.webp', 'thumb_path' => null, 'category' => 'pool', 'sort_order' => 1, 'created_at' => now()]);
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/rooms/gallery', ['do' => 'photo_alt', 'photo_id' => (string)$id, 'alt' => 'Front', 'category' => 'exterior']);
    assert_eq('exterior', val('SELECT category FROM property_photos WHERE id = ?', [$id]));
    http('POST', '/dashboard/rooms/gallery', ['do' => 'photo_alt', 'photo_id' => (string)$id, 'alt' => 'Front', 'category' => 'nonsense']);
    assert_eq(null, val('SELECT category FROM property_photos WHERE id = ?', [$id]));
    $body = http('GET', '/lake-house')['body'];
    assert_contains('data-lightbox', $body);
    assert_contains('srcset=', $body);
    assert_contains('data-cat="pool"', $body);
    assert_contains('Photo storage used', http('GET', '/dashboard/rooms/gallery')['body']);
}
