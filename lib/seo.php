<?php
declare(strict_types=1);

// Guest-site SEO: meta tags, canonical + hreflang, Open Graph, JSON-LD, sitemap, robots, analytics.

const PHOTO_CATEGORIES = ['exterior' => 'Exterior', 'rooms' => 'Rooms', 'bathroom' => 'Bathroom', 'pool' => 'Pool', 'food' => 'Food', 'views' => 'Views', 'activities' => 'Activities'];

// Canonical URL of a guest page (custom domain preferred), with ?lang= for non-English.
function seo_url(array $p, string $path, string $lang = 'en'): string
{
    $u = guest_url($p, $path === '/' ? '' : $path);
    if (preg_match('#^https?://[^/]+$#', $u)) $u .= '/';
    return $u . ($lang !== 'en' ? '?lang=' . $lang : '');
}

// Scheme + host that serves this property's pages and media (custom domain, else the platform).
function guest_origin(array $p): string
{
    return (string)preg_replace('#^(https?://[^/]+).*$#', '$1', guest_url($p, ''));
}

function seo_clip(string $s, int $n): string
{
    $s = trim((string)preg_replace('/\s+/', ' ', strip_tags($s)));
    return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s;
}

/**
 * <head> tags for a guest page. $o: path (for canonical/hreflang; null = noindex page), description, image (absolute URL),
 * jsonld (array or list of arrays), noindex (bool), type (og:type).
 */
function seo_head(array $p, string $title, array $o = []): string
{
    $out = '';
    $desc = seo_clip((string)($o['description'] ?? ''), 300);
    $noindex = !empty($o['noindex']) || !isset($o['path']) || $p['status'] !== 'active' || !empty($p['is_demo']);
    if ($desc !== '') $out .= '<meta name="description" content="' . h($desc) . '">' . "\n";
    if ($noindex) {
        $out .= '<meta name="robots" content="noindex, nofollow">' . "\n";
        set_header('X-Robots-Tag', 'noindex, nofollow');
    } else {
        $path = (string)$o['path'];
        $canon = seo_url($p, $path, lang());
        $out .= '<link rel="canonical" href="' . h($canon) . '">' . "\n";
        foreach (property_languages($p) as $l) $out .= '<link rel="alternate" hreflang="' . h($l === 'zh' ? 'zh-Hans' : $l) . '" href="' . h(seo_url($p, $path, $l)) . '">' . "\n";
        $out .= '<link rel="alternate" hreflang="x-default" href="' . h(seo_url($p, $path)) . '">' . "\n";
        $out .= '<meta property="og:url" content="' . h($canon) . '">' . "\n";
    }
    $out .= '<meta property="og:type" content="' . h($o['type'] ?? 'website') . '">' . "\n";
    $out .= '<meta property="og:title" content="' . h($title) . '">' . "\n";
    $out .= '<meta property="og:site_name" content="' . h($p['name']) . '">' . "\n";
    $out .= '<meta property="og:locale" content="' . h(['en' => 'en_US', 'de' => 'de_DE', 'fr' => 'fr_FR', 'ru' => 'ru_RU', 'zh' => 'zh_CN', 'si' => 'si_LK', 'ta' => 'ta_LK'][lang()]) . '">' . "\n";
    if ($desc !== '') $out .= '<meta property="og:description" content="' . h($desc) . '">' . "\n";
    $out .= '<meta name="twitter:card" content="' . (!empty($o['image']) ? 'summary_large_image' : 'summary') . '">' . "\n";
    if (!empty($o['image'])) $out .= '<meta property="og:image" content="' . h($o['image']) . '"><meta name="twitter:image" content="' . h($o['image']) . '">' . "\n";
    foreach (isset($o['jsonld']['@type']) ? [$o['jsonld']] : ($o['jsonld'] ?? []) as $ld) {
        $out .= '<script type="application/ld+json">' . str_replace('</', '<\/', e_json(['@context' => 'https://schema.org'] + $ld)) . '</script>' . "\n";
    }
    return $out . analytics_head($p);
}

function abs_photo_url(array $p, ?string $path): ?string
{
    $u = photo_url((int)$p['id'], $path);
    return $u ? guest_origin($p) . $u : null;
}

function property_price_range(array $p): ?string
{
    $r = row('SELECT MIN(base_rate) lo, MAX(base_rate) hi FROM room_types WHERE property_id = ? AND is_active = 1', [$p['id']]);
    if (!$r || $r['lo'] === null) return null;
    return $r['lo'] === $r['hi'] ? money($r['lo'], $p['currency']) : money($r['lo'], $p['currency']) . ' – ' . money($r['hi'], $p['currency']);
}

function property_amenity_names(int $pid): array
{
    return array_column(rows('SELECT DISTINCT a.name FROM room_type_amenities r JOIN amenities a ON a.id = r.amenity_id JOIN room_types rt ON rt.id = r.room_type_id AND rt.property_id = r.property_id
        WHERE r.property_id = ? AND a.is_active = 1 AND rt.is_active = 1 ORDER BY a.name', [$pid]), 'name');
}

function property_jsonld(array $p, array $photos): array
{
    $ld = ['@type' => $p['type'] === 'hotel' ? 'Hotel' : 'LodgingBusiness', 'name' => $p['name'], 'url' => seo_url($p, '/')];
    if ($p['description']) $ld['description'] = seo_clip((string)tr((int)$p['id'], 'property', (int)$p['id'], 'description', $p['description']), 500);
    $imgs = array_values(array_filter(array_map(fn($ph) => abs_photo_url($p, $ph['path']), array_slice($photos, 0, 6))));
    if ($imgs) $ld['image'] = $imgs;
    $ld['address'] = array_filter(['@type' => 'PostalAddress', 'streetAddress' => $p['address'], 'addressLocality' => $p['city'], 'addressRegion' => $p['district'], 'addressCountry' => $p['country']]);
    if ($p['latitude'] !== null && $p['longitude'] !== null) $ld['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float)$p['latitude'], 'longitude' => (float)$p['longitude']];
    if ($p['phone']) $ld['telephone'] = $p['phone'];
    if ($p['email']) $ld['email'] = $p['email'];
    if ($pr = property_price_range($p)) $ld['priceRange'] = $pr;
    $ld['checkinTime'] = substr((string)$p['check_in_time'], 0, 5);
    $ld['checkoutTime'] = substr((string)$p['check_out_time'], 0, 5);
    if ($am = property_amenity_names((int)$p['id'])) $ld['amenityFeature'] = array_map(fn($n) => ['@type' => 'LocationFeatureSpecification', 'name' => $n, 'value' => true], $am);
    return $ld;
}

function room_jsonld(array $p, array $rt, array $photos): array
{
    $url = seo_url($p, '/rooms/' . $rt['slug']);
    $ld = ['@type' => 'HotelRoom', 'name' => $rt['name'], 'url' => $url, 'containedInPlace' => ['@type' => $p['type'] === 'hotel' ? 'Hotel' : 'LodgingBusiness', 'name' => $p['name'], 'url' => seo_url($p, '/')],
        'occupancy' => ['@type' => 'QuantitativeValue', 'maxValue' => (int)$rt['max_occupancy']]];
    if ($rt['description']) $ld['description'] = seo_clip((string)$rt['description'], 500);
    if ($rt['bed_config']) $ld['bed'] = $rt['bed_config'];
    if ($rt['size_sqm']) $ld['floorSize'] = ['@type' => 'QuantitativeValue', 'value' => (float)$rt['size_sqm'], 'unitCode' => 'MTK'];
    $imgs = array_values(array_filter(array_map(fn($ph) => abs_photo_url($p, $ph['path']), array_slice($photos, 0, 6))));
    if ($imgs) $ld['image'] = $imgs;
    $offer = ['@type' => 'Offer', 'url' => $url, 'price' => number_format((float)$rt['base_rate'], 2, '.', ''), 'priceCurrency' => $p['currency'], 'availability' => 'https://schema.org/InStock',
        'priceSpecification' => ['@type' => 'UnitPriceSpecification', 'price' => number_format((float)$rt['base_rate'], 2, '.', ''), 'priceCurrency' => $p['currency'], 'unitText' => 'night']];
    return [$ld, $offer + ['itemOffered' => ['@type' => 'HotelRoom', 'name' => $rt['name']]]];
}

/* ---------- Sitemap & robots ---------- */

function sitemap_xml(array $p): string
{
    $paths = ['/'];
    foreach (rows('SELECT slug FROM room_types WHERE property_id = ? AND is_active = 1 AND slug IS NOT NULL ORDER BY sort_order, id', [$p['id']]) as $r) $paths[] = '/rooms/' . $r['slug'];
    $langs = property_languages($p);
    $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
    foreach ($paths as $path) {
        foreach ($langs as $l) {
            $x .= '  <url><loc>' . h(seo_url($p, $path, $l)) . '</loc>';
            foreach ($langs as $l2) $x .= '<xhtml:link rel="alternate" hreflang="' . h($l2 === 'zh' ? 'zh-Hans' : $l2) . '" href="' . h(seo_url($p, $path, $l2)) . '"/>';
            $x .= "</url>\n";
        }
    }
    return $x . '</urlset>' . "\n";
}

const NOINDEX_PATHS = ['/details', '/extras', '/review/', '/payment/', '/manage/', '/status/', '/cancel/', '/quote/', '/unsubscribe/', '/thanks/', '/enquiry'];

// robots.txt for a custom domain ($p) or the platform host (null).
function robots_txt(?array $p): string
{
    if ($p) {
        $out = "User-agent: *\n";
        foreach (NOINDEX_PATHS as $d) $out .= "Disallow: $d\n";
        return $out . 'Sitemap: ' . guest_url($p, '/sitemap.xml') . "\n";
    }
    $out = "User-agent: *\nDisallow: /dashboard\nDisallow: /admin\nDisallow: /login\nDisallow: /account\nDisallow: /_system\nDisallow: /payments\n";
    foreach (rows("SELECT p.* FROM properties p WHERE p.status = 'active' AND p.is_demo = 0 AND NOT EXISTS (SELECT 1 FROM property_domains d WHERE d.property_id = p.id AND d.verified_at IS NOT NULL) ORDER BY p.id") as $pp) {
        foreach (NOINDEX_PATHS as $d) $out .= 'Disallow: /' . $pp['slug'] . $d . "\n";
    }
    foreach (rows("SELECT p.* FROM properties p WHERE p.status = 'active' AND p.is_demo = 0 AND NOT EXISTS (SELECT 1 FROM property_domains d WHERE d.property_id = p.id AND d.verified_at IS NOT NULL) ORDER BY p.id") as $pp) {
        $out .= 'Sitemap: ' . app_url('/' . $pp['slug'] . '/sitemap.xml') . "\n";
    }
    return $out;
}

/* ---------- Analytics (per-property GA4 + Meta Pixel) ---------- */

function valid_ga4_id(?string $s): bool { return (bool)preg_match('/^G-[A-Z0-9]{4,20}$/', (string)$s); }
function valid_pixel_id(?string $s): bool { return (bool)preg_match('/^\d{6,20}$/', (string)$s); }

const PIXEL_EVENTS = ['view_item' => 'ViewContent', 'begin_checkout' => 'InitiateCheckout', 'add_payment_info' => 'AddPaymentInfo', 'purchase' => 'Purchase'];

// Queues an analytics event for the current page. $params: value, currency, items, transaction_id.
function analytics_event(string $name, array $params = []): void { $GLOBALS['__analytics'][] = [$name, $params]; }

function analytics_events(): array { return $GLOBALS['__analytics'] ?? []; }

function analytics_head(array $p): string
{
    $ga = valid_ga4_id($p['ga4_id'] ?? null) ? $p['ga4_id'] : null;
    $px = valid_pixel_id($p['meta_pixel_id'] ?? null) ? $p['meta_pixel_id'] : null;
    if (!$ga && !$px) return '';
    $js = '';
    if ($ga) $js .= '<script async src="https://www.googletagmanager.com/gtag/js?id=' . h($ga) . '"></script>'
        . "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag('js',new Date());gtag('config'," . e_json($ga) . ");</script>\n";
    if ($px) $js .= "<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init'," . e_json($px) . ");fbq('track','PageView');</script>\n";
    foreach (analytics_events() as [$name, $params]) {
        if ($ga) $js .= '<script>gtag("event",' . e_json($name) . ',' . e_json((object)$params) . ');</script>' . "\n";
        if ($px && isset(PIXEL_EVENTS[$name])) $js .= '<script>fbq("track",' . e_json(PIXEL_EVENTS[$name]) . ',' . e_json((object)array_intersect_key($params, ['value' => 1, 'currency' => 1])) . ');</script>' . "\n";
    }
    return $js;
}

// The purchase event fires once per confirmed booking: the first guest page view after confirmation claims it.
function claim_purchase_event(array $b): bool
{
    if (!in_array($b['status'], ['confirmed', 'checked_in', 'checked_out'], true)) return false;
    return q('UPDATE bookings SET analytics_purchase_at = NOW() WHERE id = ? AND property_id = ? AND analytics_purchase_at IS NULL', [$b['id'], $b['property_id']])->rowCount() === 1;
}

/* ---------- Video ---------- */

// YouTube / Vimeo link → privacy-friendly embed URL, or null.
function video_embed_url(?string $url): ?string
{
    $url = trim((string)$url);
    if (preg_match('#^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $url, $m)) return 'https://www.youtube-nocookie.com/embed/' . $m[1];
    if (preg_match('#^https?://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d{5,12})#', $url, $m)) return 'https://player.vimeo.com/video/' . $m[1] . '?dnt=1';
    return null;
}

/* ---------- Storage ---------- */

function property_storage_bytes(int $pid): int
{
    $dir = storage_path() . '/photos/p' . $pid;
    if (!is_dir($dir)) return 0;
    $n = 0;
    foreach (new DirectoryIterator($dir) as $f) if ($f->isFile()) $n += $f->getSize();
    return $n;
}

function human_bytes(int $b): string
{
    foreach (['B', 'KB', 'MB', 'GB'] as $i => $u) if ($b < 1024 ** ($i + 1) || $u === 'GB') return ($i ? number_format($b / 1024 ** $i, 1) : $b) . ' ' . $u;
    return $b . ' B';
}
