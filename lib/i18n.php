<?php
declare(strict_types=1);

// Guest-facing translations. UI strings: lang/{code}.php returns [English text => translation]; a missing entry shows English.
// Property content (descriptions, room names, add-ons, policies): `translations` table, falling back to the English column.

const LANGUAGES = ['en' => 'English', 'de' => 'Deutsch', 'fr' => 'Français', 'ru' => 'Русский', 'zh' => '中文', 'si' => 'සිංහල', 'ta' => 'தமிழ்'];
// Sinhala and Tamil show only where feature local_languages is on (Phase 8).
const LOCAL_LANGUAGES = ['si', 'ta'];

function languages_for(?int $pid): array
{
    return $pid && feature_on('local_languages', $pid) ? LANGUAGES : array_diff_key(LANGUAGES, array_flip(LOCAL_LANGUAGES));
}
const LANG_COOKIE = 'tdd_lang';

function lang(): string { return $GLOBALS['__lang'] ?? 'en'; }

function set_lang(string $code): void
{
    $GLOBALS['__lang'] = isset(LANGUAGES[$code]) ? $code : 'en';
}

function lang_table(string $code): array
{
    static $cache = [];
    if ($code === 'en') return [];
    if (!isset($cache[$code])) {
        $f = dirname(__DIR__) . '/lang/' . $code . '.php';
        $cache[$code] = is_file($f) ? (array)require $f : [];
    }
    return $cache[$code];
}

// t('Hello {name}', ['name' => 'Ana']). The key is the English text.
function t(string $s, array $vars = []): string
{
    $out = lang_table(lang())[$s] ?? $s;
    if ($vars) $out = strtr($out, array_combine(array_map(fn($k) => '{' . $k . '}', array_keys($vars)), array_map('strval', array_values($vars))));
    return $out;
}

// "1 night" / "3 nights" style, both forms translated.
function tn(int $n, string $one, string $many): string { return t($n === 1 ? $one : $many, ['n' => $n]); }

function property_languages(array $p): array
{
    $l = array_values(array_intersect(array_map('trim', explode(',', (string)($p['languages'] ?? 'en'))), array_keys(languages_for(isset($p['id']) ? (int)$p['id'] : null))));
    return in_array('en', $l, true) ? $l : array_merge(['en'], $l);
}

// ?lang= → cookie → browser Accept-Language → English. Only languages the property offers.
function resolve_lang(array $p, array $get = [], array $cookies = [], string $accept = ''): string
{
    $ok = property_languages($p);
    foreach ([$get['lang'] ?? null, $cookies[LANG_COOKIE] ?? null] as $c) if (is_string($c) && in_array($c, $ok, true)) return $c;
    foreach (explode(',', strtolower($accept)) as $part) {
        $code = substr(trim(explode(';', $part)[0]), 0, 2);
        if (in_array($code, $ok, true)) return $code;
    }
    return 'en';
}

// Runs $fn with another language active (guest emails in the guest's language, owner emails in English).
function with_lang(string $code, callable $fn)
{
    $prev = lang();
    set_lang($code);
    try { return $fn(); } finally { set_lang($prev); }
}

/* ---------- Property content ---------- */

const TRANSLATABLE = [
    'property' => ['description' => 'Description', 'cancellation_policy' => 'Cancellation policy', 'terms' => 'Terms & conditions', 'seo_title' => 'Page title (SEO)', 'seo_description' => 'Meta description (SEO)'],
    'room_type' => ['name' => 'Name', 'description' => 'Description', 'bed_config' => 'Beds'],
    'addon' => ['name' => 'Name', 'description' => 'Description'],
];

function translations_for(int $pid, string $lang): array
{
    $k = $pid . ':' . $lang;
    if (!isset($GLOBALS['__tr_cache'][$k])) {
        $GLOBALS['__tr_cache'][$k] = [];
        foreach (rows('SELECT entity_type, entity_id, field, text FROM translations WHERE property_id = ? AND lang = ?', [$pid, $lang]) as $r) {
            $GLOBALS['__tr_cache'][$k][$r['entity_type'] . ':' . $r['entity_id'] . ':' . $r['field']] = $r['text'];
        }
    }
    return $GLOBALS['__tr_cache'][$k];
}

// Translated property content, or the English value.
function tr(int $pid, string $type, int $id, string $field, ?string $english): ?string
{
    if (lang() === 'en') return $english;
    $v = translations_for($pid, lang())["$type:$id:$field"] ?? '';
    return $v !== '' ? $v : $english;
}

// Applies translations to a row in place (only the translatable fields).
function tr_row(int $pid, string $type, array $row): array
{
    foreach (array_keys(TRANSLATABLE[$type]) as $f) if (array_key_exists($f, $row)) $row[$f] = tr($pid, $type, (int)$row['id'], $f, $row[$f]);
    return $row;
}

function save_translation(int $pid, string $type, int $id, string $field, string $lang, string $text): void
{
    if (!isset(TRANSLATABLE[$type][$field]) || !isset(LANGUAGES[$lang]) || $lang === 'en') throw new InvalidArgumentException('Bad translation target.');
    $text = trim($text);
    if ($text === '') q('DELETE FROM translations WHERE property_id = ? AND entity_type = ? AND entity_id = ? AND field = ? AND lang = ?', [$pid, $type, $id, $field, $lang]);
    else q('INSERT INTO translations (property_id, entity_type, entity_id, field, lang, text) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE text = VALUES(text)',
        [$pid, $type, $id, $field, $lang, mb_substr($text, 0, 20000)]);
    unset($GLOBALS['__tr_cache']);
}

// Machine translation for the dashboard "Auto-translate" button. Returns [field key => text]; the owner reviews before saving.
function auto_translate(array $texts, string $lang): array
{
    $key = env('OPENAI_API_KEY');
    if (!$key) throw new RuntimeException('Auto-translate is not set up (OPENAI_API_KEY is missing).');
    $texts = array_filter($texts, fn($t) => trim((string)$t) !== '');
    if (!$texts) return [];
    $body = e_json(['model' => env('OPENAI_MODEL', 'gpt-4o-mini'), 'response_format' => ['type' => 'json_object'], 'temperature' => 0.2, 'messages' => [
        ['role' => 'system', 'content' => 'You translate hotel and villa booking website content into ' . LANGUAGES[$lang] . '. Keep the meaning, tone, line breaks, names of places and brands. Reply with a JSON object with the same keys and the translated strings as values.'],
        ['role' => 'user', 'content' => e_json($texts)],
    ]]);
    $res = http_request('POST', 'https://api.openai.com/v1/chat/completions', $body, ['Authorization: Bearer ' . $key, 'Content-Type: application/json'], 60);
    if ($res['status'] !== 200) throw new RuntimeException('The translation service returned an error (' . $res['status'] . ').');
    $out = json_decode((string)(json_decode($res['body'], true)['choices'][0]['message']['content'] ?? ''), true);
    if (!is_array($out)) throw new RuntimeException('The translation service gave an unreadable answer.');
    return array_map('strval', array_intersect_key($out, $texts));
}

// Small HTTPS client (verified TLS). Tests replace it with $GLOBALS['__http_fake'].
function http_request(string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 20): array
{
    if (isset($GLOBALS['__http_fake'])) return ($GLOBALS['__http_fake'])($method, $url, $body, $headers);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_FOLLOWLOCATION => false] + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
    $resp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) throw new RuntimeException('Network error: ' . $err);
    return ['status' => $status, 'body' => (string)$resp];
}
