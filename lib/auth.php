<?php
declare(strict_types=1);

const REMEMBER_COOKIE = 'tddbook_remember';
const PASSWORD_MIN = 10;

// Per-request context (reset by dispatch()): user, property, role, memberships.
function &ctx(): array
{
    if (!isset($GLOBALS['__ctx'])) $GLOBALS['__ctx'] = [];
    return $GLOBALS['__ctx'];
}

// Changes whenever the password changes or two-step sign-in is switched on or off, so old sessions end.
function pw_fingerprint(array $u): string { return substr(hash('sha256', $u['password_hash'] . (empty($u['totp_enabled_at']) ? '' : '|' . $u['totp_enabled_at'])), 0, 16); }

function current_user(): ?array
{
    $c = &ctx();
    if (array_key_exists('user', $c)) return $c['user'];
    $u = null;
    $id = (int)($_SESSION['uid'] ?? 0);
    if ($id) {
        $u = row('SELECT * FROM users WHERE id = ?', [$id]);
        if ($u && !hash_equals(pw_fingerprint($u), (string)($_SESSION['pwv'] ?? ''))) {
            $u = null;
            unset($_SESSION['uid'], $_SESSION['pwv'], $_SESSION['property_id']);
        }
    }
    if (!$u) $u = remember_login();
    return $c['user'] = $u;
}

function is_super_admin(): bool { return (bool)(current_user()['is_super_admin'] ?? false); }

function home_path_for(array $u): string { return $u['is_super_admin'] ? '/admin' : '/dashboard'; }

// Signs in without asking for a second step: pages use begin_login() (lib/twostep.php).
function login_user(array $u, bool $remember = false): void
{
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['pwv'] = pw_fingerprint($u);
    unset($_SESSION['property_id']);
    q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$u['id']]);
    if ($remember) {
        $token = random_token();
        q('UPDATE users SET remember_token = ? WHERE id = ?', [hash('sha256', $token), $u['id']]);
        set_app_cookie(REMEMBER_COOKIE, $u['id'] . '|' . $token, time() + 60 * 60 * 24 * 30);
    }
    $c = &ctx();
    $c['user'] = row('SELECT * FROM users WHERE id = ?', [$u['id']]);
    log_activity('auth.login', ['user_id' => (int)$u['id']]);
}

function logout_user(): void
{
    $u = current_user();
    if ($u) {
        q('UPDATE users SET remember_token = NULL WHERE id = ?', [$u['id']]);
        log_activity('auth.logout', ['user_id' => (int)$u['id']]);
    }
    set_app_cookie(REMEMBER_COOKIE, '', time() - 3600);
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    $c = &ctx();
    $c = [];
}

function remember_login(): ?array
{
    $raw = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
    if (!preg_match('/^(\d+)\|([a-f0-9]{64})$/', $raw, $m)) return null;
    $u = row('SELECT * FROM users WHERE id = ?', [(int)$m[1]]);
    if (!$u || !$u['remember_token'] || !hash_equals($u['remember_token'], hash('sha256', $m[2]))) {
        set_app_cookie(REMEMBER_COOKIE, '', time() - 3600);
        return null;
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['pwv'] = pw_fingerprint($u);
    return $u;
}

function set_app_cookie(string $name, string $value, int $expires): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    setcookie($name, $value, ['expires' => $expires, 'path' => '/', 'secure' => str_starts_with(app_url(), 'https://'), 'httponly' => true, 'samesite' => 'Lax']);
}

// Too many failed logins for this email (8) or this IP (25) in 15 minutes.
function login_blocked(string $email): bool
{
    $since = date('Y-m-d H:i:s', time() - 900);
    $byEmail = (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'auth.login_failed' AND created_at >= ? AND JSON_UNQUOTE(JSON_EXTRACT(meta, '$.email')) = ?", [$since, $email]);
    $byIp = (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'auth.login_failed' AND created_at >= ? AND ip = ?", [$since, client_ip()]);
    return $byEmail >= 8 || $byIp >= 25;
}

// One-time tokens for password reset and a new login email (60 min) and invites (7 days). Only the hash is stored.
function create_password_token(int $userId, string $purpose, ?string $newEmail = null): string
{
    $token = random_token();
    $ttl = $purpose === 'invite' ? 60 * 60 * 24 * 7 : 60 * 60;
    insert('password_tokens', [
        'user_id' => $userId, 'purpose' => $purpose, 'new_email' => $newEmail, 'token_hash' => hash('sha256', $token),
        'expires_at' => date('Y-m-d H:i:s', time() + $ttl), 'created_at' => now(),
    ]);
    return $token;
}

function find_password_token(string $token, string $purpose): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    return row('SELECT t.*, u.email, u.name FROM password_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.purpose = ? AND t.used_at IS NULL AND t.expires_at > NOW()', [hash('sha256', $token), $purpose]);
}

function set_user_password(int $userId, string $password): void
{
    q('UPDATE users SET password_hash = ?, remember_token = NULL WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $userId]);
    q('UPDATE password_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$userId]);
}

function password_problem(string $p, string $confirm): ?string
{
    if (mb_strlen($p) < PASSWORD_MIN) return 'Use at least ' . PASSWORD_MIN . ' characters.';
    if ($p !== $confirm) return 'The two passwords don\'t match.';
    return null;
}

function invite_link(string $token): string { return app_url('/invite?token=' . $token); }
function reset_link(string $token): string { return app_url('/reset-password?token=' . $token); }

// Emails a set-password link. The link opens the person's whole account, on every property, so only the person (by email)
// and super admins may ever see it: never show it to a property's team.
function send_invite(array $user, array $property, string $role): string
{
    $link = invite_link(create_password_token((int)$user['id'], 'invite'));
    send_mail($user['email'], 'You\'re invited to manage ' . $property['name'], mail_layout(
        'You\'re invited',
        '<p>Hi ' . h($user['name']) . ',</p><p>You\'ve been added to <b>' . h($property['name']) . '</b> on ' . BRAND . ' as <b>' . h(ROLE_LABELS[$role] ?? $role) . '</b>. Set your password to sign in. This link works for 7 days.</p>',
        'Set my password', $link));
    return $link;
}

// Create (or find) a user and give them a role on a property. Returns [user, inviteLinkOrNull].
// New users get a set-password invite; existing users are just added and notified.
function add_user_to_property(int $propertyId, string $name, string $email, string $role): array
{
    $email = mb_strtolower(trim($email));
    $property = row('SELECT * FROM properties WHERE id = ?', [$propertyId]);
    $user = row('SELECT * FROM users WHERE email = ?', [$email]);
    $link = null;
    if (!$user) {
        $id = insert('users', ['name' => $name, 'email' => $email, 'password_hash' => null, 'created_at' => now(), 'updated_at' => now()]);
        $user = row('SELECT * FROM users WHERE id = ?', [$id]);
    }
    $existing = row('SELECT * FROM property_users WHERE property_id = ? AND user_id = ?', [$propertyId, $user['id']]);
    if ($existing) {
        q('UPDATE property_users SET role = ? WHERE id = ?', [$role, $existing['id']]);
    } else {
        insert('property_users', ['property_id' => $propertyId, 'user_id' => $user['id'], 'role' => $role, 'created_at' => now()]);
    }
    $roleLabel = ROLE_LABELS[$role] ?? $role;
    if (!$user['password_hash']) {
        $link = send_invite($user, $property, $role);
    } else {
        send_mail($email, 'You now have access to ' . $property['name'], mail_layout(
            'New property access',
            '<p>Hi ' . h($user['name']) . ',</p><p>You\'ve been added to <b>' . h($property['name']) . '</b> on ' . BRAND . ' as <b>' . h($roleLabel) . '</b>. Sign in with your existing password.</p>',
            'Sign in', app_url('/login')));
    }
    return [$user, $link];
}
