<?php
declare(strict_types=1);

const TDD_COLOR = '#0B4D3B';
const TDD_ACCENT = '#D9B37A';

function icon(string $name): string
{
    $p = [
        'check' => '<path d="M5 12.5l4.5 4.5L19 7"/>',
        'home' => '<path d="M3 10.5 12 3l9 7.5V21h-6v-6H9v6H3z"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'list' => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'bed' => '<path d="M3 18V7M3 13h18v5M21 13a4 4 0 0 0-4-4h-6v4"/><circle cx="7" cy="10" r="1.5"/>',
        'tag' => '<path d="M20 12 12 20l-9-9V3h8z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/>',
        'building' => '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M9 22v-4h6v4M8 6h.01M16 6h.01M12 6h.01M12 10h.01M12 14h.01M16 10h.01M16 14h.01M8 10h.01M8 14h.01"/>',
        'card' => '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
        'globe' => '<circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20 15 15 0 0 1 0-20"/>',
        'activity' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
        'menu' => '<path d="M3 6h18M3 12h18M3 18h18"/>',
    ][$name] ?? '';
    return '<svg class="ico" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

// Sidebar navigation, in labelled groups: [label => [[href, label, icon, soon?], ...]].
function admin_nav(): array
{
    return [
        'Workspace' => [['/admin', 'Dashboard', 'home'], ['/admin/properties', 'Properties', 'building'], ['/admin/signups', 'Sign-ups', 'list'], ['/admin/bookings', 'Bookings', 'list'], ['/admin/payment-conflicts', 'Payment conflicts', 'activity'], ['/admin/payment-checks', 'Payment checks', 'card'], ['/admin/billing', 'Billing', 'card'], ['/admin/disputes', 'Disputes', 'list'], ['/admin/support', 'Support', 'activity']],
        'Platform' => [['/admin/plans', 'Plans', 'card'], ['/admin/organisations', 'Property groups', 'building'], ['/admin/amenities', 'Amenities', 'tag'], ['/admin/domains', 'Domains', 'globe'], ['/admin/activity', 'Activity log', 'activity'], ['/admin/features', 'Features', 'settings'], ['/admin/health', 'System health', 'activity'], ['/admin/demo', 'Demo', 'globe']],
    ];
}

function dashboard_nav(): array
{
    if (current_role() === 'housekeeping') return ['Workspace' => feature_on('housekeeping', tenant_id()) ? [['/dashboard/housekeeping', 'Housekeeping', 'list']] : []];
    $account = [];
    if (can('settings.edit') || can('payments.edit')) $account[] = ['/dashboard/settings', 'Settings', 'settings'];
    $account[] = ['/dashboard/team', 'Team', 'users'];
    if (can('activity.view') && feature_on('owner_activity_log', tenant_id())) $account[] = ['/dashboard/activity', 'Activity', 'activity'];
    $money = can('reports.view') ? [['/dashboard/reports', 'Reports', 'activity'], ['/dashboard/billing', BRAND . ' billing', 'card']] : [];
    if (can('reports.view') && feature_on('advanced_analytics', tenant_id())) array_splice($money, 1, 0, [['/dashboard/reports/insights', 'Insights', 'activity']]);
    if (count(portfolio_properties(current_user())) >= 2) $account[] = ['/account/portfolio', 'All properties', 'building'];
    if (can('bookings.override') && feature_on('payment_checks', tenant_id())) array_unshift($money, ['/dashboard/payment-checks', 'Payment checks', 'card']);
    $setup = current_property()['status'] === 'draft' && can('settings.edit') && feature_on('setup_guide', tenant_id()) ? [['/dashboard/setup', 'Setup guide', 'settings']] : [];
    $guestNav = [];
    if (can('bookings.manage') && feature_on('guest_crm', tenant_id())) $guestNav[] = ['/dashboard/guests', 'Guests', 'users'];
    if (can('bookings.manage') && feature_on('enquiries', tenant_id())) $guestNav[] = ['/dashboard/enquiries', 'Enquiries', 'list'];
    if (can('bookings.manage') && feature_on('gift_vouchers', tenant_id())) $guestNav[] = ['/dashboard/vouchers', 'Gift vouchers', 'list'];
    if (can('housekeeping.view') && feature_on('housekeeping', tenant_id())) $guestNav[] = ['/dashboard/housekeeping', 'Housekeeping', 'bed'];
    if (can('support.use') && feature_on('support_tickets', tenant_id())) $account[] = ['/dashboard/support', 'Support', 'activity'];
    return [
        'Workspace' => [...(feature_on('owner_app', tenant_id()) && can('bookings.manage') ? [['/dashboard/today', 'Today', 'calendar']] : []), ['/dashboard', 'Overview', 'home'], ...$setup, ['/dashboard/bookings', 'Bookings', 'list'], ...$guestNav, ['/dashboard/calendar', 'Calendar', 'calendar'], ['/dashboard/channels', 'Channels', 'calendar']],
        'Property' => array_merge([['/dashboard/rooms', 'Rooms', 'bed'], ['/dashboard/rates', 'Rates', 'tag'], ['/dashboard/promotions', 'Promotions', 'tag'], ['/dashboard/addons', 'Add-ons', 'card']], $money),
        'Account' => $account,
    ];
}

// $o: zone (admin|dashboard|bare|public), active (path), property (for public pages)
function layout_start(string $title, array $o = []): void
{
    $zone = $o['zone'] ?? 'bare';
    $active = $o['active'] ?? request_path();
    $u = $zone === 'bare' || $zone === 'public' ? null : current_user();
    $p = $zone === 'dashboard' ? current_property() : ($o['property'] ?? null);
    $brand = $p ? safe_color($p['primary_color'], TDD_COLOR) : TDD_COLOR;
    $brand2 = $p ? safe_color($p['secondary_color'], TDD_ACCENT) : TDD_ACCENT;
    $ink = contrast_ink($brand);
    $shell = in_array($zone, ['admin', 'dashboard'], true);
    $GLOBALS['__shell'] = $shell;
    ?><!doctype html>
<html lang="<?= h($zone === 'public' ? (lang() === 'zh' ? 'zh-Hans' : lang()) : 'en') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h(!empty($o['full_title']) ? $title : $title . ' · ' . ($p['name'] ?? BRAND)) ?></title>
<?= $o['head'] ?? '' ?>
<link rel="preload" href="/assets/fonts/poppins-400.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/assets/fonts/poppins-500.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/assets/app.css?v=16">
<style>:root{--brand:<?= h($brand) ?>;--brand-ink:<?= h($ink) ?>;--brand-2:<?= h($brand2) ?>}</style>
<script src="/assets/app.js?v=8" defer></script>
<?php $app = $zone === 'dashboard' && $p && feature_on('owner_app', (int)$p['id']); if ($app): ?>
<link rel="manifest" href="/app.webmanifest">
<meta name="theme-color" content="<?= h(TDD_COLOR) ?>">
<link rel="apple-touch-icon" href="/assets/icons/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="<?= h(BRAND) ?>">
<?php endif; ?>
</head>
<body class="zone-<?= h($zone) ?>"<?= $app ? ' data-sw="/sw.js"' : '' ?><?= !empty($GLOBALS['__frame_ok']) ? ' data-embed="' . h(t('Your browser opens bookings in a new tab.')) . '|' . h(t('Continue in a new tab')) . '" data-embed-check="' . h($GLOBALS['__embed_check'] ?? '') . '"' : '' ?>>
<?php if (!is_production() && $zone !== 'public'): ?><div class="env-bar"><?= h(strtoupper(app_env())) ?> — test data only</div><?php endif; ?>
<?php if ($shell):
    $roleLabel = $zone === 'admin' ? 'Super admin' : (ROLE_LABELS[current_role() ?? ''] ?? '') . (!empty(ctx()['acting_as_admin']) ? ' · admin view' : ''); ?>
<header class="mobilebar">
  <button class="icon-btn nav-toggle" type="button" data-nav-toggle aria-label="Open menu" aria-controls="sidebar" aria-expanded="false"><?= icon('menu') ?></button>
  <a class="brand" href="<?= $zone === 'admin' ? '/admin' : '/dashboard' ?>"><?= h($zone === 'admin' ? BRAND : ($p['name'] ?? BRAND)) ?></a>
</header>
<div class="shell">
  <nav class="sidebar" id="sidebar" aria-label="Main">
    <a class="side-brand" href="<?= $zone === 'admin' ? '/admin' : '/dashboard' ?>">
      <?php if ($zone === 'dashboard' && $p && ($logo = logo_url($p))): ?><img src="<?= h($logo) ?>" alt="" class="brand-logo"><?php else: ?><span class="brand-mark" aria-hidden="true"><?= h(mb_strtoupper(mb_substr($zone === 'admin' ? BRAND : ($p['name'] ?? BRAND), 0, 1))) ?></span><?php endif; ?>
      <span><?= h($zone === 'admin' ? BRAND : ($p['name'] ?? BRAND)) ?></span>
    </a>
    <?php foreach ($zone === 'admin' ? admin_nav() : dashboard_nav() as $group => $items): if (!$items) continue; ?>
      <p class="side-label"><?= h($group) ?></p>
      <?php foreach ($items as $item):
          [$href, $label, $ic] = $item;
          $on = $href === $active || ($href !== '/admin' && $href !== '/dashboard' && str_starts_with($active, $href . '/')); ?>
        <a href="<?= h($href) ?>" class="side-link<?= $on ? ' on' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= icon($ic) ?><span><?= h($label) ?></span><?php if (!empty($item[3])): ?><em class="soon">Soon</em><?php endif; ?></a>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <?php if ($u): ?>
      <details class="menu side-user">
        <summary aria-label="Account menu"><span class="avatar"><?= h(mb_strtoupper(mb_substr($u['name'], 0, 1) . (mb_substr(strstr($u['name'], ' ') ?: '', 1, 1)))) ?></span><span class="su-text"><b><?= h($u['name']) ?></b><small><?= h($roleLabel) ?></small></span><span class="su-chev" aria-hidden="true">⌃</span></summary>
        <div class="menu-pop">
          <p class="menu-name"><?= h($u['name']) ?><small><?= h($u['email']) ?></small></p>
          <?php if ($u['is_super_admin']): ?><a href="/admin">Super admin</a><?php endif; ?>
          <?php if ($zone === 'admin' && memberships((int)$u['id'])): ?><a href="/dashboard">Property dashboard</a><?php endif; ?>
          <a href="/account">My account</a>
          <form method="post" action="/logout"><?= csrf_field() ?><button type="submit" class="link">Sign out</button></form>
        </div>
      </details>
    <?php endif; ?>
  </nav>
  <div class="panel">
  <?php if ($zone === 'dashboard'): ?>
    <div class="panel-top">
      <?php property_switcher(); ?>
      <?php if ($p && $p['status'] === 'active'): ?><a class="btn sm ghost" href="<?= h(app_url('/' . $p['slug'])) ?>" target="_blank" rel="noopener">View booking page ↗</a><?php endif; ?>
    </div>
  <?php endif; ?>
  <main class="main" id="main">
  <?php if ($zone === 'dashboard' && !empty(ctx()['acting_as_admin'])): ?><div class="flash info">You're viewing this property as super admin. <a href="/admin/properties/<?= (int)$p['id'] ?>">Back to admin</a></div><?php endif; ?>
  <?php if ($zone === 'dashboard' && $p && $p['status'] !== 'active'): ?><div class="flash warn">This property is <b><?= h($p['status']) ?></b>, so its booking page isn't public. <?= BRAND ?> will switch it on when you're ready.</div><?php endif; ?>
  <?php if ($zone === 'dashboard' && demo_read_only()): ?><div class="flash info">You're looking around a demo with made-up bookings. Nothing you press changes anything.</div><?php endif; ?>
  <?php if ($zone === 'dashboard' && $p && ($od = property_overdue_statements((int)$p['id']))): ?><div class="flash warn" role="alert">Your <?= BRAND ?> statement <?= h($od[0]['number']) ?> is more than 30 days overdue.<?= booking_page_suspended($p) ? ' <b>Your booking page is closed to new online bookings until it is paid.</b>' : '' ?> <?php if (can('reports.view')): ?><a href="/dashboard/billing/<?= (int)$od[0]['id'] ?>">View statement</a><?php endif; ?></div><?php endif; ?>
<?php else: ?>
<main class="bare <?= $zone === 'public' ? 'public' : '' ?>">
<?php endif; ?>
<?php foreach (take_flashes() as $f): ?>
  <?php if ($f['kind'] === 'link'): ?>
    <div class="flash info copy-row"><span><?= h($f['msg']) ?></span><input type="text" readonly value="<?= h($f['url']) ?>" aria-label="Link"><button type="button" class="btn sm" data-copy>Copy</button></div>
  <?php else: ?>
    <div class="flash <?= h($f['kind']) ?>" role="status"><?= h($f['msg']) ?></div>
  <?php endif; ?>
<?php endforeach;
}

function layout_end(): void
{
    $shell = !empty($GLOBALS['__shell']);
    echo $shell ? "  </main>\n  </div>\n</div>\n" : "</main>\n";
    echo "</body>\n</html>\n";
}

function property_switcher(): void
{
    $ms = ctx()['memberships'] ?? [];
    $p = current_property();
    if (count($ms) < 2 || !$p) return;
    echo '<form method="post" action="/dashboard/switch" class="switcher">' . csrf_field() . '<label class="sr-only" for="switch">Property</label><select id="switch" name="property_id" data-autosubmit>';
    foreach ($ms as $m) echo '<option value="' . (int)$m['id'] . '"' . ((int)$m['id'] === (int)$p['id'] ? ' selected' : '') . '>' . h($m['name']) . '</option>';
    echo '</select><noscript><button class="btn sm">Go</button></noscript></form>';
}

function page_head(string $title, string $sub = '', string $actions = ''): void
{
    echo '<div class="page-head"><div><h1>' . h($title) . '</h1>' . ($sub !== '' ? '<p class="muted">' . h($sub) . '</p>' : '') . '</div>' . ($actions !== '' ? '<div class="actions">' . $actions . '</div>' : '') . '</div>';
}

function badge(string $text, string $kind = ''): string { return '<span class="badge ' . h($kind) . '">' . h($text) . '</span>'; }

function status_badge(string $status): string
{
    $k = ['active' => 'ok', 'draft' => '', 'suspended' => 'err', 'pending' => 'warn', 'failed' => 'err'][$status] ?? '';
    return badge(ucfirst($status), $k);
}

function settings_tabs(string $active): void
{
    $tabs = [];
    if (can('settings.edit')) {
        $tabs['/dashboard/settings'] = 'Property details';
        $tabs['/dashboard/settings/policies'] = 'Stay & policies';
        $tabs['/dashboard/settings/branding'] = 'Branding';
    }
    if (can('payments.edit')) $tabs['/dashboard/settings/payments'] = 'Payments';
    if (can('settings.edit')) { $tabs['/dashboard/settings/website'] = 'Website & SEO'; $tabs['/dashboard/settings/translations'] = 'Translations'; $tabs['/dashboard/settings/widget'] = 'Website widget'; }
    if (can('settings.edit') && feature_on('guest_messages', tenant_id())) $tabs['/dashboard/settings/messages'] = 'Guest emails';
    if (can('settings.edit') && growth_settings_on(tenant_id())) $tabs['/dashboard/settings/growth'] = 'Reviews & offers';
    echo '<nav class="tabs" aria-label="Settings">';
    foreach ($tabs as $href => $label) echo '<a href="' . h($href) . '"' . ($href === $active ? ' class="on" aria-current="page"' : '') . '>' . h($label) . '</a>';
    echo '</nav>';
}

// Shared GET/POST handling for the property settings forms.
function property_settings_form(string $title, array $names, string $path, string $intro = ''): void
{
    $p = current_property();
    $values = $p;
    $errors = [];
    if (is_post()) {
        [$data, $errors] = validate_property($names, $_POST, (int)$p['id']);
        if (!$errors) {
            update_current_property($data);
            $changes = change_set($p, $data);
            log_activity('settings.updated', ['property_id' => tenant_id(), 'entity_type' => 'property', 'entity_id' => tenant_id(), 'meta' => ['section' => $title, 'fields' => array_keys($changes), 'changes' => $changes]]);
            flash('Saved.');
            redirect($path);
        }
        $values = array_merge($values, array_intersect_key($_POST, array_flip($names)));
    }
    layout_start($title, ['zone' => 'dashboard', 'active' => '/dashboard/settings']);
    page_head('Settings', $intro);
    settings_tabs($path);
    if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
    echo '<form method="post" action="' . h($path) . '" class="card form">' . csrf_field() . '<div class="grid-2">' . fields(property_defs(), $names, $values, $errors) . '</div><div class="form-actions"><button class="btn pri" type="submit">Save</button></div></form>';
    layout_end();
}
