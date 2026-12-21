<?php
declare(strict_types=1);

// The WordPress plugin (wordpress/isthoppu-booking) and its download on Settings → Website widget.

function test_widget_page_offers_the_wordpress_plugin(): void
{
    $p = make_property(['slug' => 'hill-stay']);
    act_as(owner_of($p), $p);
    $s = http('GET', '/dashboard/settings/widget');
    assert_status(200, $s);
    assert_contains('/assets/downloads/isthoppu-booking.zip', $s['body']);
    assert_contains('<code>hill-stay</code>', $s['body'], 'the property address to enter in WordPress');
    assert_contains('[isthoppu_search]', $s['body']);
}

function test_wordpress_plugin_versions_agree_and_zip_is_current(): void
{
    $dir = APP_ROOT . '/wordpress/isthoppu-booking';
    $main = (string)file_get_contents($dir . '/isthoppu-booking.php');
    preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $main, $header);
    preg_match("/ISTHOPPU_BOOKING_VERSION = '([^']+)'/", $main, $const);
    preg_match('/^Stable tag:\s*(\S+)/m', (string)file_get_contents($dir . '/readme.txt'), $readme);
    assert_eq($header[1] ?? 'header', $const[1] ?? 'constant', 'plugin header and constant');
    assert_eq($header[1] ?? 'header', $readme[1] ?? 'readme', 'plugin header and readme stable tag');
    assert_contains("defined('ABSPATH') || exit;", $main, 'the plugin must not run outside WordPress');

    $zip = APP_ROOT . '/assets/downloads/isthoppu-booking.zip';
    assert_true(is_file($zip), 'the download exists');
    if (!class_exists('ZipArchive')) return;
    $z = new ZipArchive();
    assert_true($z->open($zip) === true, 'the download opens');
    foreach (['isthoppu-booking.php', 'readme.txt', 'uninstall.php'] as $f) {
        assert_eq(file_get_contents($dir . '/' . $f), $z->getFromName('isthoppu-booking/' . $f), "zip has the current $f: rebuild assets/downloads/isthoppu-booking.zip");
    }
    $z->close();
}
