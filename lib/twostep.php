<?php
declare(strict_types=1);

// Two-step sign-in: password, then a 6-digit code from an authenticator app (TOTP, RFC 6238) or a one-time recovery code.
// Anyone can switch it on under My account. Every way to sign in must go through begin_login(), never login_user() alone.

const TWO_STEP_MINUTES = 10;  // time to enter the code after the password
const TWO_STEP_TRIES = 6;     // wrong codes per person in 15 minutes
const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function base32_encode_bytes(string $bytes): string
{
    $bits = '';
    foreach (str_split($bytes) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    return implode('', array_map(fn($b) => BASE32[bindec(str_pad($b, 5, '0'))], str_split($bits, 5)));
}

function base32_decode_text(string $text): string
{
    $bits = '';
    foreach (str_split($text) as $c) $bits .= str_pad(decbin((int)strpos(BASE32, $c)), 5, '0', STR_PAD_LEFT);
    return implode('', array_map(fn($b) => strlen($b) === 8 ? chr(bindec($b)) : '', str_split($bits, 8)));
}

function new_totp_secret(): string { return base32_encode_bytes(random_bytes(20)); }
function totp_step(): int { return intdiv(time(), 30); }

function totp_code(string $secret, int $step): string
{
    $h = hash_hmac('sha1', pack('J', $step), base32_decode_text($secret), true);
    $n = unpack('N', substr($h, ord($h[19]) & 15, 4))[1] & 0x7fffffff;
    return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}

// The step a code belongs to (now, or 30 seconds either side for clocks that are a bit off), or null.
function totp_match(string $secret, string $code): ?int
{
    foreach ([0, -1, 1] as $d) if (hash_equals(totp_code($secret, totp_step() + $d), $code)) return totp_step() + $d;
    return null;
}

function two_step_on(array $u): bool { return !empty($u['totp_enabled_at']); }

function two_step_blocked(int $userId): bool
{
    return (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'auth.code_failed' AND user_id = ? AND created_at >= ?", [$userId, date('Y-m-d H:i:s', time() - 900)]) >= TWO_STEP_TRIES;
}

/** Checks an app code or a recovery code. Each works once. Returns an error text, or null when it is right. */
function check_two_step(array $u, string $input): ?string
{
    $uid = (int)$u['id'];
    if (two_step_blocked($uid)) return 'Too many wrong codes. Wait 15 minutes and try again.';
    $code = strtolower((string)preg_replace('/[\s-]+/', '', $input));
    if (preg_match('/^\d{6}$/', $code)) {
        try { $step = totp_match((string)decrypt_secret($u['totp_secret'], "user:totp:$uid"), $code); } catch (RuntimeException $e) {
            error_log('[tdd-booking] two-step: ' . $e->getMessage());
            $step = null;
        }
        if ($step !== null && q('UPDATE users SET totp_last_step = ? WHERE id = ? AND totp_last_step < ?', [$step, $uid, $step])->rowCount() === 1) return null;
    } elseif (preg_match('/^[a-f0-9]{12}$/', $code)
        && q('UPDATE user_recovery_codes SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL', [now(), $uid, hash('sha256', $code)])->rowCount() === 1) {
        log_activity('auth.recovery_code_used', ['user_id' => $uid]);
        return null;
    }
    log_activity('auth.code_failed', ['user_id' => $uid]);
    return 'That code isn\'t right, or it was already used. Wait for a new one and try again.';
}

/** After the password (or a reset link) was right: signs in, or asks for the code first. Returns where to send the browser. */
function begin_login(array $u, bool $remember = false, ?string $next = null): string
{
    unset($_SESSION['two_step']);
    if (!two_step_on($u)) {
        login_user($u, $remember);
        return $next ?? home_path_for($u);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    $_SESSION['two_step'] = ['uid' => (int)$u['id'], 'pwv' => pw_fingerprint($u), 'remember' => $remember, 'next' => $next, 'until' => time() + TWO_STEP_MINUTES * 60];
    return '/login/code';
}

// The person who passed the first step, or null when that was too long ago or their password changed since.
function two_step_user(): ?array
{
    $s = $_SESSION['two_step'] ?? null;
    if (!$s) return null;
    $u = row('SELECT * FROM users WHERE id = ?', [$s['uid']]);
    if ($u && $s['until'] >= time() && hash_equals(pw_fingerprint($u), $s['pwv'])) return $u;
    unset($_SESSION['two_step']);
    return null;
}

/** Switches it on once the app shows a right code. Other devices are signed out. Returns the recovery codes, or null when the code is wrong. */
function enable_two_step(array $u, string $secret, string $code): ?array
{
    $uid = (int)$u['id'];
    $step = totp_match($secret, (string)preg_replace('/\s+/', '', $code));
    if ($step === null) return null;
    q('UPDATE users SET totp_secret = ?, totp_enabled_at = ?, totp_last_step = ?, remember_token = NULL WHERE id = ?', [encrypt_secret($secret, "user:totp:$uid"), now(), $step, $uid]);
    log_activity('auth.two_step_on', ['user_id' => $uid]);
    return new_recovery_codes($uid);
}

function disable_two_step(array $u): void
{
    $uid = (int)$u['id'];
    q('UPDATE users SET totp_secret = NULL, totp_enabled_at = NULL, totp_last_step = 0, remember_token = NULL WHERE id = ?', [$uid]);
    q('DELETE FROM user_recovery_codes WHERE user_id = ?', [$uid]);
    log_activity('auth.two_step_off', ['user_id' => $uid]);
    send_mail($u['email'], 'Two-step sign-in was switched off', mail_layout('Two-step sign-in is off', '<p>Hi ' . h($u['name']) . ',</p><p>Your account now only needs a password. If this wasn\'t you, reset your password straight away.</p>', 'Reset my password', app_url('/forgot-password')));
}

// Ten new codes; the old ones stop working. Only their hashes are stored, so they can be shown once.
function new_recovery_codes(int $userId): array
{
    q('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
    $codes = [];
    while (count($codes) < 10) {
        $c = bin2hex(random_bytes(6));
        insert('user_recovery_codes', ['user_id' => $userId, 'code_hash' => hash('sha256', $c), 'created_at' => now()]);
        $codes[] = implode('-', str_split($c, 4));
    }
    return $codes;
}
