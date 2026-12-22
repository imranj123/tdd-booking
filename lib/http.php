<?php
declare(strict_types=1);

// Thrown to stop a request with a ready response (redirects, errors, files).
final class Halt extends Exception
{
    public function __construct(public int $status, public string $body = '', public array $headers = [])
    {
        parent::__construct("HTTP $status");
    }
}

function redirect(string $to): never { throw new Halt(302, '', ['Location' => $to]); }

function abort(int $status, string $message = ''): never
{
    throw new Halt($status, render_error_page($status, $message));
}

function render_error_page(int $status, string $message = ''): string
{
    $titles = [403 => 'You don\'t have access to this page', 404 => 'Page not found', 405 => 'Not allowed', 419 => 'This form expired', 500 => 'Something went wrong'];
    $defaults = [403 => 'If you think you should, ask the property owner or ' . BRAND . ' support.', 404 => 'Check the address and try again.', 419 => 'Go back, refresh the page and try again.', 500 => 'Please try again in a moment.'];
    ob_start();
    layout_start($titles[$status] ?? 'Error', ['zone' => 'bare']);
    echo '<div class="card narrow center"><p class="eyebrow">Error ' . $status . '</p><h1>' . h($titles[$status] ?? 'Error') . '</h1><p class="muted">' . h($message ?: ($defaults[$status] ?? '')) . '</p><p><a class="btn" href="/">Go to start</a></p></div>';
    layout_end();
    return (string)ob_get_clean();
}

function check_csrf(): void
{
    $sent = (string)($_POST['_token'] ?? '');
    if ($sent === '' || !hash_equals((string)($_SESSION['csrf'] ?? ''), $sent)) {
        if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) abort(419, 'The upload was too large. Try a smaller file.');
        abort(419);
    }
}

function request_path(): string
{
    $p = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    $p = (string)preg_replace('#/+#', '/', $p);
    return $p === '/' ? '/' : rtrim($p, '/');
}

/*
 * Routes: [methods, path pattern, zone, page file, options]
 * Zones:  guest (anyone), user (signed in), admin (super admin), dashboard (signed in + property),
 *         public (anyone), system (deploy key header, no CSRF).
 * Options: perm (needed for every method), post_perm (needed to POST), feature (dashboard only: 404 unless on for the property).
 */
function routes(): array
{
    return [
        ['GET|POST', '/login', 'guest', 'auth/login'],
        ['POST', '/logout', 'user', 'auth/logout'],
        ['GET|POST', '/forgot-password', 'guest', 'auth/forgot'],
        ['GET|POST', '/join', 'guest', 'auth/join'],
        ['GET|POST', '/reset-password', 'guest', 'auth/set_password'],
        ['GET|POST', '/invite', 'guest', 'auth/set_password'],
        ['GET|POST', '/account', 'user', 'account'],
        ['GET|POST', '/confirm-email', 'user', 'confirm_email'],
        ['GET|POST', '/account/two-step', 'user', 'two_step'],
        ['GET', '/account/portfolio', 'user', 'portfolio'],
        ['GET|POST', '/login/code', 'guest', 'auth/code'],
        ['GET|POST', '/demo', 'guest', 'auth/demo'],

        ['GET', '/admin', 'admin', 'admin/home'],
        ['GET', '/admin/properties', 'admin', 'admin/properties'],
        ['GET|POST', '/admin/signups', 'admin', 'admin/signups'],
        ['GET|POST', '/admin/properties/new', 'admin', 'admin/property_form'],
        ['GET', '/admin/properties/{id}', 'admin', 'admin/property_show'],
        ['POST', '/admin/properties/{id}/delete', 'admin', 'admin/property_delete'],
        ['POST', '/admin/properties/{id}/go-live', 'admin', 'admin/property_go_live'],
        ['GET|POST', '/admin/properties/{id}/edit', 'admin', 'admin/property_form'],
        ['POST', '/admin/properties/{id}/owner', 'admin', 'admin/property_owner'],
        ['POST', '/admin/properties/{id}/open', 'admin', 'admin/property_open'],
        ['GET', '/admin/plans', 'admin', 'admin/plans'],
        ['GET|POST', '/admin/plans/new', 'admin', 'admin/plan_form'],
        ['GET|POST', '/admin/plans/{id}/edit', 'admin', 'admin/plan_form'],
        ['GET|POST', '/admin/amenities', 'admin', 'admin/amenities'],
        ['GET|POST', '/admin/domains', 'admin', 'admin/domains'],
        ['GET', '/admin/activity', 'admin', 'admin/activity'],
        ['GET|POST', '/admin/features', 'admin', 'admin/features'],
        ['GET', '/admin/health', 'admin', 'admin/health'],
        ['GET', '/admin/bookings', 'admin', 'admin/bookings'],
        ['GET', '/admin/payment-conflicts', 'admin', 'admin/payment_conflicts'],
        ['GET|POST', '/admin/payment-checks', 'admin', 'admin/payment_checks'],
        ['GET', '/admin/disputes', 'admin', 'admin/disputes'],
        ['GET', '/admin/support', 'admin', 'admin/support'],
        ['GET|POST', '/admin/organisations', 'admin', 'admin/organisations'],
        ['GET|POST', '/admin/support/{id}', 'admin', 'admin/support'],
        ['GET|POST', '/admin/disputes/{id}', 'admin', 'admin/disputes'],
        ['GET|POST', '/admin/demo', 'admin', 'admin/demo'],

        ['GET', '/dashboard', 'dashboard', 'dashboard/home'],
        ['GET', '/dashboard/today', 'dashboard', 'dashboard/today', ['perm' => 'bookings.manage', 'feature' => 'owner_app']],
        ['GET', '/dashboard/choose', 'user', 'dashboard/choose'],
        ['POST', '/dashboard/switch', 'user', 'dashboard/switch'],
        ['GET', '/dashboard/bookings', 'dashboard', 'dashboard/bookings'],
        ['GET', '/dashboard/bookings/export', 'dashboard', 'dashboard/bookings', ['csv' => true]],
        ['GET|POST', '/dashboard/bookings/new', 'dashboard', 'dashboard/booking_new', ['perm' => 'bookings.manage']],
        ['GET|POST', '/dashboard/bookings/{id}', 'dashboard', 'dashboard/booking_show', ['post_perm' => 'bookings.manage']],
        ['GET|POST', '/dashboard/calendar', 'dashboard', 'dashboard/calendar', ['post_perm' => 'calendar.edit']],
        ['GET|POST', '/dashboard/rooms', 'dashboard', 'dashboard/rooms', ['post_perm' => 'inventory.edit']],
        ['GET|POST', '/dashboard/rooms/new', 'dashboard', 'dashboard/room_form', ['perm' => 'inventory.edit']],
        ['GET|POST', '/dashboard/rooms/gallery', 'dashboard', 'dashboard/gallery', ['post_perm' => 'inventory.edit']],
        ['GET|POST', '/dashboard/rooms/{id}', 'dashboard', 'dashboard/room_form', ['post_perm' => 'inventory.edit']],
        ['GET|POST', '/dashboard/rates', 'dashboard', 'dashboard/rates', ['post_perm' => 'inventory.edit']],
        ['GET', '/dashboard/rates/suggestions', 'dashboard', 'dashboard/price_suggestions', ['perm' => 'reports.view', 'feature' => 'price_suggestions']],
        ['GET|POST', '/dashboard/rates/seasons/new', 'dashboard', 'dashboard/season_form', ['perm' => 'inventory.edit']],
        ['GET|POST', '/dashboard/rates/seasons/{id}', 'dashboard', 'dashboard/season_form', ['perm' => 'inventory.edit']],
        ['GET', '/dashboard/promotions', 'dashboard', 'dashboard/promotions'],
        ['GET|POST', '/dashboard/promotions/new', 'dashboard', 'dashboard/promotions', ['perm' => 'inventory.edit', 'id' => 'new']],
        ['GET|POST', '/dashboard/promotions/{id}', 'dashboard', 'dashboard/promotions', ['perm' => 'inventory.edit']],
        ['GET', '/dashboard/addons', 'dashboard', 'dashboard/addons'],
        ['GET', '/dashboard/addons/schedule', 'dashboard', 'dashboard/addons', ['id' => 'schedule']],
        ['GET|POST', '/dashboard/addons/new', 'dashboard', 'dashboard/addons', ['perm' => 'inventory.edit', 'id' => 'new']],
        ['GET|POST', '/dashboard/addons/{id}', 'dashboard', 'dashboard/addons', ['perm' => 'inventory.edit']],
        ['GET|POST', '/dashboard/settings', 'dashboard', 'dashboard/settings', ['perm' => 'settings.edit']],
        ['GET|POST', '/dashboard/settings/policies', 'dashboard', 'dashboard/settings_policies', ['perm' => 'settings.edit']],
        ['GET|POST', '/dashboard/settings/branding', 'dashboard', 'dashboard/settings_branding', ['perm' => 'settings.edit']],
        ['GET|POST', '/dashboard/settings/payments', 'dashboard', 'dashboard/settings_payments', ['perm' => 'payments.edit']],
        ['GET', '/dashboard/activity', 'dashboard', 'dashboard/activity', ['perm' => 'activity.view', 'feature' => 'owner_activity_log']],
        ['GET|POST', '/dashboard/setup', 'dashboard', 'dashboard/setup', ['perm' => 'settings.edit', 'feature' => 'setup_guide']],
        ['GET|POST', '/dashboard/payment-checks', 'dashboard', 'dashboard/payment_checks', ['perm' => 'bookings.override', 'feature' => 'payment_checks']],
        ['GET|POST', '/dashboard/billing/{id}/lines/{line}', 'dashboard', 'dashboard/dispute', ['perm' => 'reports.view', 'feature' => 'commission_disputes']],
        ['GET', '/dashboard/bookings/{id}/slips/{slip}', 'dashboard', 'dashboard/payment_slip', ['perm' => 'bookings.manage', 'feature' => 'payment_slips']],
        ['GET|POST', '/dashboard/bookings/{id}/change', 'dashboard', 'dashboard/booking_change', ['perm' => 'bookings.manage', 'feature' => 'booking_changes']],
        ['GET|POST', '/dashboard/housekeeping', 'dashboard', 'dashboard/housekeeping', ['perm' => 'housekeeping.view', 'feature' => 'housekeeping']],
        ['GET|POST', '/dashboard/support', 'dashboard', 'dashboard/support', ['perm' => 'support.use', 'feature' => 'support_tickets']],
        ['GET|POST', '/dashboard/support/{id}', 'dashboard', 'dashboard/support', ['perm' => 'support.use', 'feature' => 'support_tickets']],
        ['GET', '/dashboard/guests', 'dashboard', 'dashboard/guests', ['perm' => 'bookings.manage', 'feature' => 'guest_crm']],
        ['GET|POST', '/dashboard/guests/{id}', 'dashboard', 'dashboard/guests', ['perm' => 'bookings.manage', 'feature' => 'guest_crm']],
        ['GET', '/dashboard/vouchers', 'dashboard', 'dashboard/vouchers', ['perm' => 'bookings.manage', 'feature' => 'gift_vouchers']],
        ['GET|POST', '/dashboard/vouchers/new', 'dashboard', 'dashboard/vouchers', ['perm' => 'bookings.manage', 'feature' => 'gift_vouchers', 'id' => 'new']],
        ['GET|POST', '/dashboard/vouchers/{id}', 'dashboard', 'dashboard/vouchers', ['perm' => 'bookings.manage', 'feature' => 'gift_vouchers']],
        ['GET', '/dashboard/enquiries', 'dashboard', 'dashboard/enquiries', ['perm' => 'bookings.manage', 'feature' => 'enquiries']],
        ['GET|POST', '/dashboard/enquiries/{id}', 'dashboard', 'dashboard/enquiries', ['perm' => 'bookings.manage', 'feature' => 'enquiries']],
        ['GET|POST', '/dashboard/settings/messages', 'dashboard', 'dashboard/settings_messages', ['perm' => 'settings.edit', 'feature' => 'guest_messages']],
        ['GET|POST', '/dashboard/team', 'dashboard', 'dashboard/team', ['post_perm' => 'team.manage']],

        ['GET', '/media/logo/{id}', 'public', 'media_logo'],
        ['GET', '/media/photos/{pid}/{file}', 'public', 'media_photo'],
        ['GET', '/_system/health', 'public', 'system/health'],
        ['POST', '/_system/migrate', 'system', 'system/migrate'],
        ['POST', '/_system/seed', 'system', 'system/seed'],
        ['POST', '/_system/expire-holds', 'system', 'system/expire_holds'],
        ['POST', '/payments/payhere/notify', 'webhook', 'webhook_payhere'],
        ['POST', '/payments/payments-lk/{id}/notify', 'webhook', 'webhook_payments_lk'],
        ['POST', '/_system/daily', 'system', 'system/daily'],
        ['GET', '/dashboard/reports', 'dashboard', 'dashboard/reports', ['perm' => 'reports.view']],
        ['GET', '/dashboard/reports/insights', 'dashboard', 'dashboard/insights', ['perm' => 'reports.view', 'feature' => 'advanced_analytics']],
        ['GET', '/dashboard/billing', 'dashboard', 'dashboard/billing', ['perm' => 'reports.view']],
        ['GET', '/dashboard/billing/{id}', 'dashboard', 'dashboard/billing', ['perm' => 'reports.view']],
        ['GET', '/dashboard/billing/{id}/pdf', 'dashboard', 'dashboard/billing', ['perm' => 'reports.view', 'pdf' => true]],
        ['GET|POST', '/admin/billing', 'admin', 'admin/billing'],
        ['GET|POST', '/admin/billing/{id}', 'admin', 'admin/statement'],
        ['GET', '/admin/billing/{id}/pdf', 'admin', 'admin/statement', ['pdf' => true]],
        ['GET', '/widget.js', 'public', 'widget_js'],
        ['GET', '/widget/{slug}.json', 'public', 'widget_json'],
        ['GET|POST', '/dashboard/settings/website', 'dashboard', 'dashboard/settings_website', ['perm' => 'settings.edit']],
        ['GET|POST', '/dashboard/settings/translations', 'dashboard', 'dashboard/settings_translations', ['perm' => 'settings.edit']],
        ['GET', '/ical/{token}.ics', 'public', 'ical_feed'],
        ['POST', '/_system/ical-sync', 'system', 'system/ical_sync'],
        ['GET|POST', '/dashboard/channels', 'dashboard', 'dashboard/channels', ['post_perm' => 'calendar.edit']],
        ['GET|POST', '/dashboard/channels/manager', 'dashboard', 'dashboard/channel_manager', ['perm' => 'calendar.edit', 'post_perm' => 'inventory.edit', 'feature' => 'channel_manager']],
        ['GET|POST', '/dashboard/channels/events/{event}', 'dashboard', 'dashboard/channel_convert', ['perm' => 'bookings.manage']],
        ['GET|POST', '/dashboard/settings/growth', 'dashboard', 'dashboard/settings_growth', ['perm' => 'settings.edit']],
        ['GET|POST', '/dashboard/settings/widget', 'dashboard', 'dashboard/settings_widget', ['perm' => 'settings.edit']],
    ];
}

function route_regex(string $pattern): string
{
    // {file} = a stored media file name; every other {param} is a numeric id.
    $re = str_replace(['.', '{file}', '{slug}', '{token}'], ['\.', '(?P<file>[a-z0-9-]+\.(?:webp|jpg|png))', '(?P<slug>[a-z0-9-]+)', '(?P<token>[a-f0-9]{48,48})'], $pattern);
    return '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $re) . '$#';
}

// Runs one request and returns [status, headers, body]. Used by index.php and the tests.
function dispatch(): array
{
    $GLOBALS['__ctx'] = [];
    $GLOBALS['__headers'] = [];
    $level = ob_get_level();
    ob_start();
    try {
        handle_request();
        $body = (string)ob_get_clean();
        return [200, $GLOBALS['__headers'], $body];
    } catch (Halt $h) {
        while (ob_get_level() > $level) ob_end_clean();
        return [$h->status, $h->headers, $h->body];
    } catch (Throwable $e) {
        while (ob_get_level() > $level) ob_end_clean();
        throw $e;
    }
}

function handle_request(): void
{
    // Per-request state: language, display currency, analytics events, caches.
    set_lang('en');
    unset($GLOBALS['__display_cur'], $GLOBALS['__tr_cache'], $GLOBALS['__fx_rates']);
    $GLOBALS['__analytics'] = [];
    $host = normalize_host((string)($_SERVER['HTTP_HOST'] ?? ''));
    $path = request_path();
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'HEAD') $method = 'GET';

    // 1. Custom domain (book.clientsite.com) → that property's public booking page.
    if (!is_platform_host($host)) {
        $p = property_for_domain($host);
        if (!$p) abort(404, 'There is no booking site at this address.');
        if (preg_match('#^/media/logo/(\d+)$#', $path, $m) && (int)$m[1] === (int)$p['id']) { run_page('media_logo', ['id' => $m[1]]); return; }
        if (preg_match(route_regex('/media/photos/{pid}/{file}'), $path, $m) && (int)$m['pid'] === (int)$p['id']) { run_page('media_photo', ['pid' => $m['pid'], 'file' => $m['file']]); return; }
        if ($path === '/robots.txt') throw new Halt(200, robots_txt($p), ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
        if (!preg_match('#^/(details|extras|enquiry|embed-check|sitemap\.xml|rooms/[a-z0-9-]+|(?:review|payment|status|cancel|manage|quote|unsubscribe|thanks)/[a-f0-9]{48}(?:/voucher)?)?$#', $path, $m)) abort(404);
        run_page('public/booking', ['property' => $p, 'base' => '', 'sub' => $m[1] ?? '']);
        return;
    }

    if ($path === '/robots.txt') throw new Halt(200, robots_txt(null), ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
    if ($path === '/app.webmanifest') throw new Halt(200, owner_app_manifest(), ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600']);
    if ($path === '/sw.js') throw new Halt(200, owner_app_worker(), ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-cache']);
    if ($path === '/google/hotels.xml') throw new Halt(200, google_hotel_list_xml(), ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
    if ($path === '/') {
        $u = current_user();
        redirect($u ? home_path_for($u) : '/login');
    }

    // 2. App routes: /admin (super admin), /dashboard (tenant from session), auth.
    foreach (routes() as $r) {
        [$methods, $pattern, $zone, $page] = $r;
        $opts = $r[4] ?? [];
        if (!preg_match(route_regex($pattern), $path, $m)) continue;
        if (!in_array($method, explode('|', $methods), true)) abort(405);
        $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
        guard_zone($zone, $path);
        if ($method === 'POST' && !in_array($zone, ['system', 'webhook'], true)) check_csrf();
        if ($method === 'POST' && in_array($zone, ['user', 'dashboard'], true) && !in_array($path, ['/logout', '/dashboard/switch'], true) && demo_read_only()) {
            flash('This is a demo, so nothing is changed.', 'info');
            redirect(str_contains($methods, 'GET') ? $path : '/dashboard');
        }
        if ($zone === 'dashboard' && current_role() === 'housekeeping' && !in_array($page, HOUSEKEEPING_ROLE_PAGES, true)) {
            if ($path === '/dashboard' && feature_on('housekeeping', tenant_id())) redirect('/dashboard/housekeeping');
            abort(403, 'Your role on this property can\'t open this page.');
        }
        if (!empty($opts['feature']) && !feature_on($opts['feature'], tenant_id())) abort(404);
        if (!empty($opts['perm']) && !can($opts['perm'])) abort(403, 'Your role on this property can\'t open this page.');
        if ($method === 'POST' && !empty($opts['post_perm']) && !can($opts['post_perm'])) abort(403, 'Only the property owner can do this.');
        run_page($page, $params + array_intersect_key($opts, ['csv' => 1, 'pdf' => 1, 'id' => 1]));
        return;
    }

    // 3. booking.thedifferencedigital.com/{slug} → property's public booking page.
    if (preg_match('#^/([a-z0-9-]+)(?:/(details|extras|enquiry|embed-check|sitemap\.xml|rooms/[a-z0-9-]+|(?:review|payment|status|cancel|manage|quote|unsubscribe|thanks)/[a-f0-9]{48}(?:/voucher)?))?$#', $path, $m) && ($p = property_for_slug($m[1]) ?? property_preview($m[1]))) {
        run_page('public/booking', ['property' => $p, 'base' => '/' . $m[1], 'sub' => $m[2] ?? '']);
        return;
    }
    abort(404);
}

function guard_zone(string $zone, string $path): void
{
    if (in_array($zone, ['user', 'admin', 'dashboard'], true)) {
        $u = current_user();
        if (!$u) redirect('/login?next=' . rawurlencode($path . (($q = (string)($_SERVER['QUERY_STRING'] ?? '')) !== '' ? '?' . $q : '')));
        if ($zone === 'admin' && !$u['is_super_admin']) abort(403);
        if ($zone === 'dashboard') load_dashboard_context($u);
    }
    if ($zone === 'system') {
        $key = (string)env('SYSTEM_KEY', '');
        $sent = (string)($_SERVER['HTTP_X_SYSTEM_KEY'] ?? '');
        if (strlen($key) < 32 || !hash_equals($key, $sent)) abort(404);
    }
}

function run_page(string $page, array $params = []): void
{
    $file = APP_ROOT . '/pages/' . $page . '.php';
    (static function () use ($file, $params) { require $file; })();
}

// Exact request body (webhook signatures). Tests set $GLOBALS['__raw_body'].
function raw_body(): string { return $GLOBALS['__raw_body'] ?? (string)file_get_contents('php://input'); }

function set_header(string $name, string $value): void { $GLOBALS['__headers'][$name] = $value; }

function start_web_session(): void
{
    $secure = str_starts_with(app_url(), 'https://');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 12));
    session_save_path(storage_path('sessions'));
    if ($secure && is_embedded_request()) {
        // Booking pop-up on another website: its own cookie, sent in iframes (SameSite=None) and kept per website (Partitioned).
        ini_set('session.use_cookies', '0');
        session_name('tddembed');
        $id = (string)($_COOKIE['tddembed'] ?? '');
        if (preg_match('/^[A-Za-z0-9,-]{22,128}$/', $id) && is_file(storage_path('sessions') . '/sess_' . $id)) session_id($id);
        session_start();
        header('Set-Cookie: tddembed=' . session_id() . '; Path=/; Secure; HttpOnly; SameSite=None; Partitioned', false);
        return;
    }
    session_name('tddbook');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function security_headers(): array
{
    $h = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self'; script-src 'self'; form-action 'self' https://sandbox.payhere.lk https://www.payhere.lk https://payments.lk https://*.payments.lk; frame-ancestors 'none'; base-uri 'self'",
        'Cache-Control' => 'no-store',
    ];
    if (!is_production()) $h['X-Robots-Tag'] = 'noindex, nofollow';
    if (!empty($GLOBALS['__frame_ok'])) { // a booking page inside the widget pop-up (embed_allowed)
        unset($h['X-Frame-Options']);
        $h['Content-Security-Policy'] = str_replace("frame-ancestors 'none'", 'frame-ancestors *', $h['Content-Security-Policy']);
    }
    return $h;
}
