<?php
declare(strict_types=1);

// Payment gateway layer. Each gateway uses the PROPERTY's own account (keys in property_payment_gateways).
// To add one: implement PaymentGateway, add a case to gateway_for(), set 'checkout' => true in PAYMENT_GATEWAYS.

interface PaymentGateway
{
    /** Starts a payment: ['type' => 'redirect_post', 'url', 'fields' => [...]], ['type' => 'redirect', 'url'] or ['type' => 'manual']. */
    public function createCheckout(array $booking, string $amount): array;

    /**
     * Checks a server-to-server notification. Returns
     * ['valid' => bool, 'order_id', 'payment_id', 'amount', 'currency', 'status' => success|pending|failed|cancelled|chargedback, 'error' => ?string].
     */
    public function verifyNotification(array $request): array;

    /** ready | not_configured */
    public function getStatus(): string;
}

final class PayHereGateway implements PaymentGateway
{
    public const SANDBOX_URL = 'https://sandbox.payhere.lk/pay/checkout';
    public const LIVE_URL = 'https://www.payhere.lk/pay/checkout';

    public function __construct(private array $property, private array $row, private array $urls = []) {}

    private function merchantId(): string { return (string)(gateway_config($this->row)['merchant_id'] ?? ''); }
    private function secret(): string { return (string)(gateway_secrets($this->row)['merchant_secret'] ?? ''); }
    public function isSandbox(): bool { return $this->row['mode'] !== 'live'; }

    public function getStatus(): string
    {
        return $this->row['is_enabled'] && $this->merchantId() !== '' && $this->secret() !== '' ? 'ready' : 'not_configured';
    }

    // hash = UPPER(md5(merchant_id + order_id + amount(2dp) + currency + UPPER(md5(merchant_secret))))
    public static function checkoutHash(string $merchantId, string $orderId, string $amount, string $currency, string $secret): string
    {
        return strtoupper(md5($merchantId . $orderId . number_format((float)$amount, 2, '.', '') . $currency . strtoupper(md5($secret))));
    }

    // md5sig = UPPER(md5(merchant_id + order_id + payhere_amount + payhere_currency + status_code + UPPER(md5(merchant_secret))))
    public static function notifySignature(string $merchantId, string $orderId, string $amount, string $currency, string $statusCode, string $secret): string
    {
        return strtoupper(md5($merchantId . $orderId . $amount . $currency . $statusCode . strtoupper(md5($secret))));
    }

    public function createCheckout(array $booking, string $amount): array
    {
        if ($this->getStatus() !== 'ready') throw new RuntimeException('PayHere is not set up for this property.');
        $amount = number_format((float)$amount, 2, '.', '');
        $name = preg_split('/\s+/', trim($booking['guest_name']), 2);
        $p = $this->property;
        return ['type' => 'redirect_post', 'url' => $this->isSandbox() ? self::SANDBOX_URL : self::LIVE_URL, 'fields' => [
            'merchant_id' => $this->merchantId(),
            'return_url' => $this->urls['return'] ?? '', 'cancel_url' => $this->urls['cancel'] ?? '', 'notify_url' => $this->urls['notify'] ?? '',
            'order_id' => $booking['reference'],
            'items' => mb_substr($p['name'] . ' · ' . $booking['nights'] . ' nights from ' . date('j M Y', strtotime($booking['check_in'])), 0, 100),
            'currency' => $booking['currency'], 'amount' => $amount,
            'first_name' => $name[0] ?? '', 'last_name' => $name[1] ?? '-', 'email' => $booking['guest_email'], 'phone' => $booking['guest_phone'],
            'address' => '-', 'city' => '-', 'country' => $booking['guest_country'] ?: 'Sri Lanka',
            'hash' => self::checkoutHash($this->merchantId(), $booking['reference'], $amount, $booking['currency'], $this->secret()),
        ]];
    }

    public function verifyNotification(array $r): array
    {
        $get = fn($k) => is_string($r[$k] ?? null) ? trim($r[$k]) : '';
        $out = ['valid' => false, 'order_id' => $get('order_id'), 'payment_id' => $get('payment_id'), 'amount' => $get('payhere_amount'),
            'currency' => $get('payhere_currency'), 'status' => 'failed', 'status_code' => $get('status_code'), 'error' => null];
        if ($this->merchantId() === '' || $this->secret() === '') { $out['error'] = 'PayHere is not set up for this property.'; return $out; }
        if (!hash_equals($this->merchantId(), $get('merchant_id'))) { $out['error'] = 'Merchant ID does not match.'; return $out; }
        $expected = self::notifySignature($get('merchant_id'), $out['order_id'], $out['amount'], $out['currency'], $out['status_code'], $this->secret());
        if (!hash_equals($expected, strtoupper($get('md5sig')))) { $out['error'] = 'Signature does not match.'; return $out; }
        $out['valid'] = true;
        $out['status'] = ['2' => 'success', '0' => 'pending', '-1' => 'cancelled', '-2' => 'failed', '-3' => 'chargedback'][$out['status_code']] ?? 'failed';
        return $out;
    }
}

/**
 * payments.lk (by Payable): hosted checkout made server to server. https://payments.lk/developers
 * Payment events carry Payments-Signature: t=<unix>,v1=<hmac sha256 of "t.rawBody">, one v1 per live secret.
 */
final class PaymentsLkGateway implements PaymentGateway
{
    public const API = 'https://api.payments.lk/v1';
    public const CURRENCIES = ['LKR', 'USD', 'GBP', 'EUR'];
    public const TOLERANCE = 300;

    public function __construct(private array $property, private array $row, private array $urls = []) {}

    private function secretKey(): string { return (string)(gateway_secrets($this->row)['secret_key'] ?? ''); }
    private function webhookSecret(): string { return (string)(gateway_secrets($this->row)['webhook_secret'] ?? ''); }
    public function mode(): string { return $this->row['mode'] === 'live' ? 'live' : 'test'; }

    public function getStatus(): string
    {
        return $this->row['is_enabled'] && $this->secretKey() !== '' && $this->webhookSecret() !== '' ? 'ready' : 'not_configured';
    }

    private function api(string $method, string $path, ?array $body = null): array
    {
        $headers = ['Authorization: Bearer ' . $this->secretKey(), 'Accept: application/json'];
        $json = null;
        if ($body !== null) {
            $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
            // Same request = same key, so a double click never makes a second checkout.
            $headers[] = 'Idempotency-Key: tdd-' . hash('sha256', $path . $json);
        }
        $res = http_request($method, self::API . $path, $json, $headers, 20);
        $data = json_decode($res['body'], true);
        return [$res['status'], is_array($data) ? $data : []];
    }

    public function createCheckout(array $booking, string $amount): array
    {
        if ($this->getStatus() !== 'ready') throw new RuntimeException('payments.lk is not set up for this property.');
        $currency = strtoupper($booking['currency']);
        if (!in_array($currency, self::CURRENCIES, true)) throw new RuntimeException("payments.lk does not take $currency.");
        // The checkout closes with the hold (payments.lk's shortest is 5 minutes).
        $left = $booking['hold_expires_at'] ? (int)ceil((strtotime($booking['hold_expires_at']) - time()) / 60) : HOLD_MINUTES;
        $body = [
            'amountCents' => to_cents($amount),
            'currency' => $currency,
            'description' => mb_substr($this->property['name'], 0, 70) . ' · ' . $booking['nights'] . ' nights from ' . date('j M Y', strtotime($booking['check_in'])),
            'reference' => $booking['reference'],
            'successUrl' => $this->urls['return'] ?? '',
            'cancelUrl' => $this->urls['cancel'] ?? '',
            'expiresInMinutes' => max(5, min(HOLD_MINUTES, $left)),
        ];
        $customer = ['name' => mb_substr(trim($booking['guest_name']), 0, 80), 'email' => $booking['guest_email']];
        $phone = preg_replace('/[\s()-]+/', '', (string)$booking['guest_phone']);
        if (preg_match('/^(\+\d{8,15}|0\d{9})$/', $phone)) $customer['phone'] = $phone;
        [$status, $data] = $this->api('POST', '/checkouts', $body + ['customer' => $customer]);
        // Guest details it won't accept must not block the payment: its own page asks for them instead.
        if ($status === 400) [$status, $data] = $this->api('POST', '/checkouts', $body);
        if ($status < 200 || $status > 299) {
            $why = $data['reason'] ?? $data['code'] ?? '';
            throw new RuntimeException("payments.lk refused the checkout ($status" . (is_string($why) && $why !== '' ? ' ' . mb_substr($why, 0, 60) : '') . ').');
        }
        $url = is_string($data['url'] ?? null) ? $data['url'] : '';
        if (!preg_match('#^https://([a-z0-9-]+\.)*payments\.lk/#', $url)) throw new RuntimeException('payments.lk returned no usable checkout address.');
        return ['type' => 'redirect', 'url' => $url];
    }

    public static function signature(string $raw, int $t, string $secret): string { return hash_hmac('sha256', $t . '.' . $raw, $secret); }

    /** $request = ['raw' => exact request body, 'signature' => Payments-Signature header]. Adds 'type' and 'mode' to the usual result. */
    public function verifyNotification(array $request): array
    {
        $raw = (string)($request['raw'] ?? '');
        $bad = fn(string $e) => ['valid' => false, 'type' => '', 'mode' => '', 'error' => $e] + $this->paymentResult([]);
        if ($this->webhookSecret() === '') return $bad('payments.lk is not set up for this property.');
        $t = 0;
        $sigs = [];
        foreach (explode(',', (string)($request['signature'] ?? '')) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) $t = (int)$v;
            elseif ($k === 'v1') $sigs[] = strtolower($v);
        }
        if (abs(time() - $t) > self::TOLERANCE) return $bad('The signature is missing or too old.');
        $expected = self::signature($raw, $t, $this->webhookSecret());
        $ok = false;
        foreach ($sigs as $s) if (hash_equals($expected, $s)) $ok = true;
        if (!$ok) return $bad('Signature does not match.');
        $event = json_decode($raw, true);
        if (!is_array($event) || !is_string($event['type'] ?? null)) return $bad('Unreadable event.');
        return ['valid' => true, 'type' => $event['type'], 'mode' => (string)($event['mode'] ?? ''), 'error' => null]
            + $this->paymentResult(is_array($event['data'] ?? null) ? $event['data'] : []);
    }

    /** Reads a checkout with our own key (return page, in case the webhook is late). Null when it can't be read. */
    public function fetchCheckout(string $id): ?array
    {
        if ($this->getStatus() !== 'ready' || !preg_match('/^chk_[a-z0-9]{10,60}$/', $id)) return null;
        [$status, $data] = $this->api('GET', '/checkouts/' . $id);
        if ($status !== 200 || !is_array($data['payment'] ?? null)) return null;
        return ['valid' => true, 'type' => 'checkout', 'mode' => (string)($data['mode'] ?? ''), 'error' => null, 'payment' => $data['payment']] + $this->paymentResult($data['payment']);
    }

    private function paymentResult(array $p): array
    {
        $s = fn($k) => is_string($p[$k] ?? null) ? $p[$k] : '';
        $scheme = $p['card']['scheme'] ?? $p['paymentMethod']['type'] ?? null;
        return ['order_id' => $s('reference'), 'payment_id' => $s('id'), 'amount' => from_cents(is_int($p['amountCents'] ?? null) ? $p['amountCents'] : 0),
            'currency' => $s('currency'), 'status' => ['succeeded' => 'success', 'failed' => 'failed'][$s('status')] ?? 'pending',
            'method' => is_string($scheme) ? mb_substr($scheme, 0, 30) : null];
    }
}

// Pay at the property / bank transfer: no online money movement. The owner confirms.
final class ManualGateway implements PaymentGateway
{
    public function __construct(private array $row) {}
    public function getStatus(): string { return $this->row['is_enabled'] ? 'ready' : 'not_configured'; }
    public function createCheckout(array $booking, string $amount): array { return ['type' => 'manual', 'provider' => $this->row['provider']]; }
    public function verifyNotification(array $request): array { return ['valid' => false, 'error' => 'Manual payments have no notifications.']; }
}

function gateway_for(array $property, string $provider, array $urls = []): ?PaymentGateway
{
    $row = property_gateways((int)$property['id'])[$provider] ?? null;
    if (!$row) return null;
    if (!empty($property['is_demo']) && empty(PAYMENT_GATEWAYS[$provider]['manual'])) return null; // the demo never takes online payments
    return match ($provider) {
        'payhere' => new PayHereGateway($property, $row, $urls),
        'payments_lk' => new PaymentsLkGateway($property, $row, $urls),
        'pay_at_property', 'bank_transfer' => new ManualGateway($row),
        default => null,
    };
}

/**
 * Gateways a guest can choose at checkout for this booking: provider => name.
 * Online gateways only when something is due now.
 */
function checkout_gateways(array $property, ?array $booking = null): array
{
    $out = [];
    foreach (property_gateways((int)$property['id']) as $provider => $row) {
        $def = PAYMENT_GATEWAYS[$provider] ?? null;
        if (!$def || empty($def['checkout']) || !$row['is_enabled']) continue;
        $g = gateway_for($property, $provider);
        if (!$g || $g->getStatus() !== 'ready') continue;
        if (empty($def['manual']) && $booking && to_cents($booking['deposit_due']) <= 0) continue;
        $out[$provider] = $def['name'] . (!empty($def['modes']) && $row['mode'] === 'sandbox' ? ' (test mode)' : '');
    }
    return $out;
}
