<?php
declare(strict_types=1);

// Self sign-up (feature `self_signup`, platform-wide: only "On for everyone" opens /join).
// Creates a draft property, its owner (no password yet) and emails a set-password link. The property stays a private
// draft until it goes live through the setup guide, so a sign-up can never take bookings or be billed on its own.

const SIGNUP_LIMIT_IP_HOUR = 3;
const SIGNUP_LIMIT_IP_DAY = 10;
const SIGNUP_LIMIT_DAY = 100; // whole platform, a brake if a bot gets through

function signup_open(): bool { return feature_mode('self_signup') === 'on'; }

function signup_defs(): array
{
    return [
        'name' => ['label' => 'Your name', 'required' => true, 'maxlen' => 120],
        'email' => ['label' => 'Email', 'type' => 'email', 'required' => true, 'maxlen' => 190],
        'phone' => ['label' => 'Phone or WhatsApp', 'required' => true, 'maxlen' => 40],
        'property_name' => ['label' => 'Property name', 'required' => true, 'maxlen' => 150],
        'property_type' => ['label' => 'Type', 'type' => 'select', 'options' => array_diff_key(PROPERTY_TYPES, ['attraction' => 1]), 'required' => true],
        'city' => ['label' => 'Town or area', 'required' => true, 'maxlen' => 100],
        'rooms' => ['label' => 'Number of rooms', 'type' => 'int', 'required' => true, 'min' => 1, 'max' => 500],
    ];
}

function signup_ip_hash(string $ip): string { return hash_hmac('sha256', $ip, (string)env('APP_KEY', 'isthoppu')); }

/** Why a sign-up from this address is refused now, or null. */
function signup_limited(string $ipHash): ?string
{
    $since = fn(int $s) => date('Y-m-d H:i:s', time() - $s);
    if ((int)val('SELECT COUNT(*) FROM signups WHERE ip_hash = ? AND created_at > ?', [$ipHash, $since(3600)]) >= SIGNUP_LIMIT_IP_HOUR
        || (int)val('SELECT COUNT(*) FROM signups WHERE ip_hash = ? AND created_at > ?', [$ipHash, $since(86400)]) >= SIGNUP_LIMIT_IP_DAY) return 'Too many sign-ups from your connection. Please try again later, or contact us.';
    if ((int)val('SELECT COUNT(*) FROM signups WHERE created_at > ?', [$since(86400)]) >= SIGNUP_LIMIT_DAY) return 'Sign-ups are paused for today. Please contact us and we will set you up.';
    return null;
}

/** A free slug from the property name: "Sunset Villa" → sunset-villa, sunset-villa-2, … */
function signup_slug(string $name): string
{
    $base = substr(trim(slugify($name), '-'), 0, 50) ?: 'property';
    if (strlen($base) < 3 || in_array($base, RESERVED_SLUGS, true)) $base = 'stay-' . $base;
    for ($i = 1; $i < 500; $i++) {
        $s = $i === 1 ? $base : "$base-$i";
        if (!in_array($s, RESERVED_SLUGS, true) && !val('SELECT 1 FROM properties WHERE slug = ?', [$s])) return $s;
    }
    return $base . '-' . bin2hex(random_bytes(3));
}

/** A free 3-letter booking code from the name: "Sunset Villa" → SUV, then other letters, then random. */
function signup_code(string $name): string
{
    $l = strtoupper((string)preg_replace('/[^a-z]/i', '', $name)) ?: 'STAY';
    $words = array_values(array_filter(preg_split('/\s+/', strtoupper((string)preg_replace('/[^a-z ]/i', '', $name)))));
    $tries = [];
    if (count($words) >= 2) $tries[] = substr($words[0], 0, 2) . $words[1][0];
    if (count($words) >= 3) $tries[] = $words[0][0] . $words[1][0] . $words[2][0];
    $tries[] = substr($l, 0, 3);
    for ($i = 1; $i < strlen($l) - 1; $i++) $tries[] = $l[0] . substr($l, $i, 2);
    foreach ($tries as $c) if (preg_match('/^[A-Z]{3}$/', $c) && !val('SELECT 1 FROM properties WHERE code = ?', [$c])) return $c;
    do { $c = ''; for ($i = 0; $i < 3; $i++) $c .= chr(65 + random_int(0, 25)); } while (val('SELECT 1 FROM properties WHERE code = ?', [$c]));
    return $c;
}

/**
 * Handles the form. Returns [errors, outcome]. Outcome 'created' or 'existing_account' both show the same "check your email"
 * page, so the form never tells anyone whether an email already has an account.
 */
function process_signup(array $in, string $ip): array
{
    if (trim((string)($in['website'] ?? '')) !== '') return [[], 'blocked']; // hidden field: bots fill it
    $ipHash = signup_ip_hash($ip);
    if ($why = signup_limited($ipHash)) return [['form' => $why], null];
    [$d, $e] = validate_fields(signup_defs(), array_keys(signup_defs()), $in);
    if (empty($in['agree'])) $e['agree'] = 'Please accept the terms to continue.';
    if ($e) return [$e, null];
    $d['email'] = mb_strtolower(trim($d['email']));
    $row = ['name' => $d['name'], 'email' => $d['email'], 'phone' => $d['phone'], 'property_name' => $d['property_name'], 'property_type' => $d['property_type'],
        'city' => $d['city'], 'rooms' => (int)$d['rooms'], 'ip_hash' => $ipHash, 'created_at' => now()];

    $user = row('SELECT * FROM users WHERE email = ?', [$d['email']]);
    if ($user) {
        // Never attach a new property to someone else's account from a public form. Tell the owner of the address instead.
        insert('signups', $row + ['user_id' => $user['id'], 'outcome' => 'existing_account']);
        try {
            send_mail($user['email'], 'You already have an ' . BRAND . ' account', mail_layout('You already have an account',
                '<p>Hi ' . h($user['name']) . ',</p><p>Someone (hopefully you) tried to sign up <b>' . h($d['property_name']) . '</b> with this email, but it already has an account. '
                . 'Sign in, or reset your password if you forgot it. To add another property to your account, reply to this email and we will set it up.</p>', 'Sign in', app_url('/login')));
        } catch (Throwable $ex) { error_log('[tdd-booking] signup mail failed: ' . $ex->getMessage()); }
        return [[], 'existing_account'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pid = insert('properties', property_defaults() + ['name' => $d['property_name'], 'slug' => signup_slug($d['property_name']), 'code' => signup_code($d['property_name']),
            'type' => $d['property_type'], 'status' => 'draft', 'city' => $d['city'], 'email' => $d['email'], 'phone' => $d['phone'], 'created_at' => now(), 'updated_at' => now()]);
        $uid = insert('users', ['name' => $d['name'], 'email' => $d['email'], 'password_hash' => null, 'created_at' => now(), 'updated_at' => now()]);
        insert('property_users', ['property_id' => $pid, 'user_id' => $uid, 'role' => 'owner', 'created_at' => now()]);
        if (feature_mode('setup_guide') === 'selected') insert('property_features', ['property_id' => $pid, 'feature' => 'setup_guide', 'created_at' => now()]);
        insert('signups', $row + ['property_id' => $pid, 'user_id' => $uid, 'outcome' => 'created']);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
    log_activity('property.signed_up', ['property_id' => $pid, 'user_id' => $uid, 'entity_type' => 'property', 'entity_id' => $pid, 'meta' => ['name' => $d['property_name'], 'rooms' => (int)$d['rooms']]]);
    signup_send_link($uid);
    $admins = array_column(rows('SELECT email FROM users WHERE is_super_admin = 1'), 'email');
    foreach ($admins as $a) {
        try {
            send_mail($a, 'New sign-up: ' . $d['property_name'], mail_layout('New sign-up',
                '<p><b>' . h($d['property_name']) . '</b> (' . h(PROPERTY_TYPES[$d['property_type']]) . ', ' . (int)$d['rooms'] . ' rooms, ' . h($d['city']) . ') signed up.</p>'
                . '<p>' . h($d['name']) . ' · ' . h($d['email']) . ' · ' . h($d['phone']) . '</p><p>It is a private draft until it goes live through the setup guide.</p>', 'Open sign-ups', app_url('/admin/signups')));
        } catch (Throwable $ex) { error_log('[tdd-booking] signup admin mail failed: ' . $ex->getMessage()); }
    }
    return [[], 'created'];
}

/** Emails the owner a set-password link (7 days). Returns the link, or null if the user already has a password. */
function signup_send_link(int $uid): ?string
{
    $u = row('SELECT * FROM users WHERE id = ?', [$uid]);
    if (!$u || $u['password_hash']) return null;
    $link = invite_link(create_password_token($uid, 'invite'));
    try {
        send_mail($u['email'], 'Welcome to ' . BRAND . ': set your password', mail_layout('Welcome to ' . BRAND,
            '<p>Hi ' . h($u['name']) . ',</p><p>Your property is set up as a private draft. Choose a password to sign in, and the setup guide will walk you through rooms, rates, photos and how guests pay you. '
            . 'Guests pay you directly; ' . BRAND . ' never holds your guests\' money.</p><p>This link works for 7 days.</p>', 'Set my password', $link));
    } catch (Throwable $ex) { error_log('[tdd-booking] signup link mail failed: ' . $ex->getMessage()); }
    return $link;
}

/** Admin list. */
function signup_rows(int $limit = 200): array
{
    return rows("SELECT s.*, p.status AS property_status, p.slug, u.password_hash IS NOT NULL AS has_password, u.last_login_at
        FROM signups s LEFT JOIN properties p ON p.id = s.property_id LEFT JOIN users u ON u.id = s.user_id
        WHERE s.outcome <> 'blocked' ORDER BY s.id DESC LIMIT " . max(1, min(1000, $limit)));
}
