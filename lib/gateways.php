<?php
declare(strict_types=1);

// Payment gateway layer. Each gateway uses the PROPERTY's own account (keys in property_payment_gateways).
// To add one: implement PaymentGateway, add a case to gateway_for(), set 'checkout' => true in PAYMENT_GATEWAYS.

interface PaymentGateway
{
    /** Starts a payment: ['type' => 'redirect_post', 'url' => ..., 'fields' => [...]] or ['type' => 'manual']. */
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
    return match ($provider) {
        'payhere' => new PayHereGateway($property, $row, $urls),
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
