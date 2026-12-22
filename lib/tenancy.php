<?php
declare(strict_types=1);

const PROPERTY_TYPES = ['villa' => 'Villa', 'hotel' => 'Hotel', 'guesthouse' => 'Guesthouse', 'attraction' => 'Attraction'];
const PROPERTY_STATUSES = ['draft' => 'Draft', 'active' => 'Active', 'suspended' => 'Suspended'];
const ROLE_LABELS = ['owner' => 'Owner', 'manager' => 'Manager', 'front_desk' => 'Front desk', 'housekeeping' => 'Housekeeping'];

// What each property role may do. Super admins acting in a dashboard count as owner.
const ROLE_PERMS = [
    'owner' => ['activity.view', 'settings.edit', 'payments.edit', 'team.manage', 'inventory.edit', 'calendar.edit', 'bookings.manage', 'bookings.override', 'reports.view', 'housekeeping.view', 'housekeeping.manage', 'support.use'],
    'manager' => ['activity.view', 'settings.edit', 'payments.edit', 'inventory.edit', 'calendar.edit', 'bookings.manage', 'bookings.override', 'reports.view', 'housekeeping.view', 'housekeeping.manage', 'support.use'],
    'front_desk' => ['calendar.edit', 'bookings.manage', 'housekeeping.view', 'housekeeping.manage'],
    'housekeeping' => ['housekeeping.view'],
];

// Slugs that can never belong to a property (they are app paths).
const RESERVED_SLUGS = ['admin', 'dashboard', 'login', 'logout', 'invite', 'account', 'forgot-password', 'reset-password', 'confirm-email',
    'media', 'assets', 'api', 'book', 'booking', 'www', 'app', 'static', 'help', 'support', 'status', '_system', 'demo', 'join', 'signup'];

// Every table that belongs to one property. Queries on these must filter by property_id.
const TENANT_TABLES = ['property_domains', 'property_payment_gateways', 'property_users', 'room_types', 'units',
    'room_type_photos', 'property_photos', 'room_type_amenities', 'rate_seasons', 'availability_blocks', 'bookings', 'booking_rooms', 'payments', 'booking_notes', 'email_log', 'stats_daily', 'statements', 'statement_lines', 'promotions', 'promotion_uses', 'addons', 'booking_addons', 'translations', 'calendar_connections', 'external_events', 'ical_conflicts', 'property_features',
    'reconciliation_items', 'commission_disputes', 'dispute_messages', 'statement_payments', 'onboarding_progress', 'booking_pace_daily',
    'guests', 'guest_notes', 'guest_message_settings', 'guest_message_log', 'enquiries', 'quotes',
    'booking_change_requests', 'booking_revisions', 'housekeeping_tasks', 'maintenance_issues', 'support_tickets', 'support_messages',
    'addon_orders', 'channel_mappings', 'channel_outbox', 'guest_registrations', 'registration_guests', 'payment_slips', 'gift_vouchers', 'gift_voucher_uses'];

/* ---------- Host / tenant resolution ---------- */

function normalize_host(string $host): string
{
    $host = strtolower(trim($host));
    $host = (string)preg_replace('/:\d+$/', '', $host);
    return rtrim($host, '.');
}

function platform_hosts(): array
{
    $hosts = [normalize_host((string)parse_url((string)env('APP_URL', ''), PHP_URL_HOST))];
    foreach (explode(',', (string)env('PLATFORM_HOSTS', '')) as $h) $hosts[] = normalize_host($h);
    return array_values(array_unique(array_filter($hosts)));
}

function is_platform_host(string $host): bool { return in_array(normalize_host($host), platform_hosts(), true); }

// Custom domain → property. Only verified domains of active properties count.
function property_for_domain(string $host): ?array
{
    return row("SELECT p.* FROM property_domains d JOIN properties p ON p.id = d.property_id
                WHERE d.domain = ? AND d.verified_at IS NOT NULL AND p.status = 'active'", [normalize_host($host)]);
}

function property_for_slug(string $slug): ?array
{
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || in_array($slug, RESERVED_SLUGS, true)) return null;
    return row("SELECT * FROM properties WHERE slug = ? AND status = 'active'", [$slug]);
}

/* ---------- Dashboard tenant (from the logged-in user's selected property) ---------- */

// The shared demo login only ever reaches demo properties, even if someone invites it to another one.
function memberships(int $userId): array
{
    return rows('SELECT p.id, p.name, p.slug, p.status, pu.role FROM property_users pu
                 JOIN properties p ON p.id = pu.property_id JOIN users u ON u.id = pu.user_id
                 WHERE pu.user_id = ? AND (u.is_demo = 0 OR p.is_demo = 1) ORDER BY p.name', [$userId]);
}

// Loads ctx property + role. Membership is re-checked on every request, so removing
// someone takes effect immediately and a tampered session can't reach another property.
function load_dashboard_context(array $u): void
{
    $c = &ctx();
    $ms = memberships((int)$u['id']);
    $c['memberships'] = $ms;
    $pid = (int)($_SESSION['property_id'] ?? 0);
    $role = null;
    if ($pid) {
        foreach ($ms as $m) if ((int)$m['id'] === $pid) $role = $m['role'];
        if (!$role && $u['is_super_admin'] && val('SELECT id FROM properties WHERE id = ?', [$pid])) $role = 'owner';
        if (!$role) { unset($_SESSION['property_id']); $pid = 0; }
    }
    if (!$pid) {
        if (count($ms) === 1) { $pid = (int)$ms[0]['id']; $role = $ms[0]['role']; $_SESSION['property_id'] = $pid; }
        elseif (count($ms) > 1) redirect('/dashboard/choose');
        elseif ($u['is_super_admin']) { flash('Open a property from the admin first.', 'info'); redirect('/admin/properties'); }
        else abort(403, 'Your account isn\'t linked to a property yet. Ask the property owner to invite you.');
    }
    $c['property'] = row('SELECT * FROM properties WHERE id = ?', [$pid]);
    $c['role'] = $role;
    $c['acting_as_admin'] = $u['is_super_admin'] && !in_array($pid, array_map(fn($m) => (int)$m['id'], $ms), true);
}

function current_property(): ?array { return ctx()['property'] ?? null; }
function current_role(): ?string { return ctx()['role'] ?? null; }
function can(string $perm): bool { return in_array($perm, ROLE_PERMS[current_role() ?? ''] ?? [], true); }

// Can this user switch into this property?
function user_can_open_property(array $u, int $propertyId): bool
{
    if ($u['is_super_admin']) return (bool)val('SELECT id FROM properties WHERE id = ?', [$propertyId]);
    return in_array($propertyId, array_map(fn($m) => (int)$m['id'], memberships((int)$u['id'])), true);
}

/* ---------- Tenant-scoped data access (dashboard code must use these) ---------- */

function tenant_id(): int
{
    $p = current_property();
    if (!$p) throw new LogicException('No property in context.');
    return (int)$p['id'];
}

function assert_tenant_table(string $table): string
{
    if (!in_array($table, TENANT_TABLES, true)) throw new LogicException("$table is not a tenant table.");
    return $table;
}

function scoped_find(string $table, int $id): ?array
{
    return row('SELECT * FROM `' . assert_tenant_table($table) . '` WHERE id = ? AND property_id = ?', [$id, tenant_id()]);
}

function scoped_rows(string $table, string $where = '1 = 1', array $args = [], string $order = 'id'): array
{
    return rows('SELECT * FROM `' . assert_tenant_table($table) . "` WHERE property_id = ? AND ($where) ORDER BY " . order_clause($order), [tenant_id(), ...$args]);
}

function scoped_count(string $table, string $where = '1 = 1', array $args = []): int
{
    return (int)val('SELECT COUNT(*) FROM `' . assert_tenant_table($table) . "` WHERE property_id = ? AND ($where)", [tenant_id(), ...$args]);
}

function scoped_insert(string $table, array $data): int
{
    unset($data['property_id']);
    return insert(assert_tenant_table($table), ['property_id' => tenant_id()] + $data);
}

function scoped_update(string $table, int $id, array $data): int
{
    unset($data['property_id']);
    return update_where(assert_tenant_table($table), $data, 'id = ? AND property_id = ?', [$id, tenant_id()]);
}

function scoped_delete(string $table, int $id): int
{
    return q('DELETE FROM `' . assert_tenant_table($table) . '` WHERE id = ? AND property_id = ?', [$id, tenant_id()])->rowCount();
}

function update_current_property(array $data): void
{
    unset($data['id'], $data['slug'], $data['status'], $data['plan_id']); // admin-only fields
    update_where('properties', $data, 'id = ?', [tenant_id()]);
}

// "https://Book.Client.com/x" -> "book.client.com"
function clean_domain(string $d): string
{
    $d = strtolower(trim($d));
    $d = (string)preg_replace('#^https?://#', '', $d);
    $d = explode('/', $d)[0];
    return rtrim($d, '.');
}

// "name", "name DESC" or "sort_order, id" — validated, never raw user input.
function order_clause(string $order): string
{
    $out = [];
    foreach (explode(',', $order) as $part) {
        if (!preg_match('/^([a-z_]+)(?: (ASC|DESC))?$/', trim($part), $m)) throw new InvalidArgumentException('Bad ORDER BY.');
        $out[] = '`' . $m[1] . '`' . (isset($m[2]) ? ' ' . $m[2] : '');
    }
    return implode(', ', $out);
}
