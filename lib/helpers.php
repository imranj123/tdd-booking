<?php
declare(strict_types=1);

// The product's name, shown to owners and guests. The company behind it (who gets paid) is The Difference Digital.
const BRAND = 'Isthoppu';

function h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function is_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }
function post(string $k, string $default = ''): string { $v = $_POST[$k] ?? $default; return is_string($v) ? trim($v) : $default; }
function query(string $k, string $default = ''): string { $v = $_GET[$k] ?? $default; return is_string($v) ? trim($v) : $default; }
function now(): string { return date('Y-m-d H:i:s'); }

function app_env(): string { return (string)env('APP_ENV', 'production'); }
function is_production(): bool { return app_env() === 'production'; }
function app_debug(): bool { return env('APP_DEBUG') === 'true'; }

// Absolute link on the platform host (used in emails, never built from the request's Host header).
function app_url(string $path = ''): string { return rtrim((string)env('APP_URL', ''), '/') . $path; }

function flash(string $msg, string $kind = 'ok'): void { $_SESSION['flash'][] = ['kind' => $kind, 'msg' => $msg]; }
// A link the user may want to copy (e.g. an invite link when email isn't set up yet).
function flash_link(string $label, string $url): void { $_SESSION['flash'][] = ['kind' => 'link', 'msg' => $label, 'url' => $url]; }
function take_flashes(): array { $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }

function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }

function safe_color(?string $c, string $fallback = '#0E4A2F'): string
{
    return preg_match('/^#[0-9a-fA-F]{6}$/', (string)$c) ? strtoupper((string)$c) : $fallback;
}

// Black or white text, whichever reads better on the given background.
function contrast_ink(string $hex): string
{
    $hex = ltrim(safe_color($hex), '#');
    [$r, $g, $b] = array_map(fn($x) => hexdec($x) / 255, str_split($hex, 2));
    $lin = fn($c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    $l = 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
    return $l > 0.45 ? '#111827' : '#FFFFFF';
}

function random_token(int $bytes = 32): string { return bin2hex(random_bytes($bytes)); }

function generate_password(int $len = 16): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < $len; $i++) $out .= $chars[random_int(0, strlen($chars) - 1)];
    return $out;
}

function nice_date(?string $d): string { return $d ? date('j M Y', strtotime($d)) : ''; }
function nice_datetime(?string $d): string { return $d ? date('j M Y, g:i a', strtotime($d)) : ''; }
function money($v, string $cur = 'LKR'): string { return $v === null || $v === '' ? '—' : $cur . ' ' . number_format((float)$v, 2); }
function pct($v): string { return $v === null || $v === '' ? '—' : rtrim(rtrim(number_format((float)$v, 2), '0'), '.') . '%'; }

// Only allow local paths for "next" / "return" redirects.
function safe_path(?string $p): ?string
{
    $p = (string)$p;
    if ($p === '' || $p[0] !== '/' || str_starts_with($p, '//') || str_contains($p, '\\') || preg_match('/[\r\n]/', $p)) return null;
    return $p;
}

// Private storage folder (outside deploys, blocked from the web by .htaccess).
function storage_path(string $sub = ''): string
{
    $base = APP_ROOT . '/storage';
    if (!is_dir($base)) @mkdir($base, 0755, true);
    if (!is_file($base . '/.htaccess')) @file_put_contents($base . '/.htaccess', "Require all denied\n");
    $dir = $sub === '' ? $base : $base . '/' . trim($sub, '/');
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir;
}

function e_json($v): string { return (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
