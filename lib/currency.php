<?php
declare(strict_types=1);

// Display-only currency conversion. Bookings are always charged in the property's own currency.

const DISPLAY_CURRENCIES = ['LKR' => 'Sri Lankan rupee', 'USD' => 'US dollar', 'EUR' => 'Euro', 'GBP' => 'British pound', 'AUD' => 'Australian dollar', 'INR' => 'Indian rupee', 'CNY' => 'Chinese yuan', 'RUB' => 'Russian rouble'];
const CURRENCY_COOKIE = 'tdd_cur';
// Guest country / browser region → likely currency.
const REGION_CURRENCY = ['US' => 'USD', 'GB' => 'GBP', 'AU' => 'AUD', 'IN' => 'INR', 'CN' => 'CNY', 'RU' => 'RUB', 'DE' => 'EUR', 'FR' => 'EUR', 'IT' => 'EUR', 'ES' => 'EUR',
    'NL' => 'EUR', 'AT' => 'EUR', 'BE' => 'EUR', 'IE' => 'EUR', 'FI' => 'EUR', 'PT' => 'EUR', 'GR' => 'EUR', 'LK' => 'LKR'];
const LANG_CURRENCY = ['de' => 'EUR', 'fr' => 'EUR', 'ru' => 'RUB', 'zh' => 'CNY'];

// Currencies the guest can switch to (always includes the property currency first).
function property_display_currencies(array $p): array
{
    $l = array_values(array_intersect(array_map('trim', explode(',', strtoupper((string)($p['display_currencies'] ?? '')))), array_keys(DISPLAY_CURRENCIES)));
    return array_values(array_unique(array_merge([$p['currency']], $l)));
}

// ?cur= → cookie → browser region (en-GB) → language → property currency.
function resolve_currency(array $p, array $get = [], array $cookies = [], string $accept = '', string $lang = 'en'): string
{
    $ok = property_display_currencies($p);
    foreach ([$get['cur'] ?? null, $cookies[CURRENCY_COOKIE] ?? null] as $c) if (is_string($c) && in_array(strtoupper($c), $ok, true)) return strtoupper($c);
    if (preg_match('/^[a-z]{2}-([a-z]{2})/i', trim($accept), $m) && ($c = REGION_CURRENCY[strtoupper($m[1])] ?? null) && in_array($c, $ok, true)) return $c;
    if (($c = LANG_CURRENCY[$lang] ?? null) && in_array($c, $ok, true)) return $c;
    return $p['currency'];
}

// Rate to convert 1 $from into $to, via USD. Null if unknown.
function fx_rate(string $from, string $to): ?float
{
    if ($from === $to) return 1.0;
    if (!isset($GLOBALS['__fx_rates'])) {
        $GLOBALS['__fx_rates'] = ['USD' => 1.0];
        foreach (rows("SELECT quote, rate FROM exchange_rates WHERE base = 'USD'") as $r) $GLOBALS['__fx_rates'][$r['quote']] = (float)$r['rate'];
    }
    $rates = $GLOBALS['__fx_rates'];
    if (empty($rates[$from]) || empty($rates[$to])) return null;
    return $rates[$to] / $rates[$from];
}

// Converted amount as a display string, or null when no rate is known.
function fx_display($amount, string $from, string $to): ?string
{
    if ($from === $to) return null;
    $r = fx_rate($from, $to);
    if ($r === null) return null;
    $v = (float)$amount * $r;
    return $to . ' ' . number_format($v, $v >= 1000 || in_array($to, ['LKR', 'INR', 'RUB'], true) ? 0 : 2);
}

// "≈ USD 120" next to a price in the property currency, when the guest picked another currency.
function approx_html($amount, string $from): string
{
    $to = $GLOBALS['__display_cur'] ?? $from;
    $s = fx_display($amount, $from, $to);
    return $s ? ' <span class="approx">≈ ' . h($s) . '</span>' : '';
}

// Daily cron: fetch USD rates from a free API. Keeps the last known rates when the fetch fails.
function refresh_exchange_rates(): int
{
    if (app_env() === 'testing' && !isset($GLOBALS['__http_fake'])) return 0;
    try {
        $res = http_request('GET', env('FX_API_URL', 'https://open.er-api.com/v6/latest/USD'));
        $data = json_decode($res['body'], true);
        $rates = $data['rates'] ?? null;
        if ($res['status'] !== 200 || !is_array($rates)) throw new RuntimeException('Bad response');
    } catch (Throwable $e) {
        log_activity('fx.refresh_failed', ['meta' => ['error' => mb_substr($e->getMessage(), 0, 200)]]);
        return 0;
    }
    $n = 0;
    foreach (array_keys(DISPLAY_CURRENCIES) as $c) {
        if (!isset($rates[$c]) || !is_numeric($rates[$c]) || (float)$rates[$c] <= 0) continue;
        q('INSERT INTO exchange_rates (base, quote, rate, fetched_at) VALUES (\'USD\', ?, ?, NOW()) ON DUPLICATE KEY UPDATE rate = VALUES(rate), fetched_at = VALUES(fetched_at)', [$c, (string)$rates[$c]]);
        $n++;
    }
    unset($GLOBALS['__fx_rates']);
    return $n;
}

// Called by the 5-minute cron: refreshes rates when none are newer than a day (so a missed daily job doesn't leave guests without
// converted prices). After a failure it waits an hour before trying again.
function refresh_exchange_rates_if_stale(): int
{
    $last = val('SELECT MAX(fetched_at) FROM exchange_rates');
    if ($last && strtotime((string)$last) > time() - 86400) return 0;
    if (val("SELECT id FROM activity_logs WHERE action = 'fx.refresh_failed' AND created_at > ? LIMIT 1", [date('Y-m-d H:i:s', time() - 3600)])) return 0;
    return refresh_exchange_rates();
}
