<?php
declare(strict_types=1);

// Payment gateways a property can connect. Guest money always goes to the PROPERTY's own account.
// To add a gateway: add an entry here (fields marked 'secret' are encrypted), then build its checkout later.
// Field names are what each provider's dashboard calls them; checkout code will read them by key.
const PAYMENT_GATEWAYS = [
    'payhere' => [
        'name' => 'PayHere',
        'checkout' => true,
        'about' => 'Sri Lankan cards, bank apps, eZ Cash, mCash and Genie. Settles to your bank in LKR.',
        'modes' => true,
        'fields' => [
            'merchant_id' => ['label' => 'Merchant ID', 'required' => true, 'pattern' => '/^[A-Za-z0-9]{3,64}$/', 'help' => 'PayHere → Settings → Domains & Credentials.'],
            'merchant_secret' => ['label' => 'Merchant secret', 'secret' => true, 'required' => true],
        ],
    ],
    'payments_lk' => [
        'name' => 'payments.lk',
        'checkout' => true,
        'about' => 'Cards, LankaQR and LankaPay, by Payable. Settles to your Sri Lankan bank account.',
        'modes' => true,
        'webhook' => '/payments/payments-lk/{property}/notify',
        'webhook_help' => 'In payments.lk → Developers, add this address as a webhook endpoint for payment.succeeded, payment.failed and checkout.expired. Then paste its signing secret here. Test and live each need their own.',
        'fields' => [
            'secret_key' => ['label' => 'Secret key', 'secret' => true, 'required' => true, 'pattern' => '/^sk_(test|live)_[A-Za-z0-9_-]+$/',
                'mode_prefix' => ['sandbox' => 'sk_test_', 'live' => 'sk_live_'], 'help' => 'Starts with sk_test_ or sk_live_.'],
            'webhook_secret' => ['label' => 'Webhook signing secret', 'secret' => true, 'required' => true, 'pattern' => '/^whsec_[A-Za-z0-9_+\/=-]+$/', 'help' => 'Starts with whsec_.'],
        ],
    ],
    'webxpay' => [
        'name' => 'WebXPay',
        'about' => 'Sri Lankan card and wallet payments.',
        'modes' => true,
        'fields' => [
            'public_key' => ['label' => 'Public key', 'type' => 'textarea', 'required' => true, 'maxlen' => 4000],
            'secret_key' => ['label' => 'Secret key', 'secret' => true, 'required' => true],
        ],
    ],
    'genie' => [
        'name' => 'Genie Business',
        'about' => 'Dialog Genie: cards and Genie wallet.',
        'modes' => true,
        'fields' => [
            'app_id' => ['label' => 'App / merchant ID', 'required' => true],
            'api_key' => ['label' => 'API key', 'secret' => true, 'required' => true],
        ],
    ],
    'stripe' => [
        'name' => 'Stripe',
        'about' => 'International cards, Apple Pay and Google Pay. Needs a Stripe account in a supported country.',
        'modes' => true,
        'fields' => [
            'publishable_key' => ['label' => 'Publishable key', 'required' => true, 'pattern' => '/^pk_(test|live)_[A-Za-z0-9]+$/', 'help' => 'Starts with pk_test_ or pk_live_.'],
            'secret_key' => ['label' => 'Secret key', 'secret' => true, 'required' => true, 'pattern' => '/^(sk|rk)_(test|live)_[A-Za-z0-9]+$/'],
            'webhook_secret' => ['label' => 'Webhook signing secret', 'secret' => true, 'pattern' => '/^whsec_[A-Za-z0-9]+$/', 'help' => 'Added when online checkout goes live.'],
        ],
    ],
    'paypal' => [
        'name' => 'PayPal',
        'about' => 'PayPal balance and cards for overseas guests.',
        'modes' => true,
        'fields' => [
            'client_id' => ['label' => 'Client ID', 'required' => true],
            'client_secret' => ['label' => 'Client secret', 'secret' => true, 'required' => true],
        ],
    ],
    'pay_at_property' => [
        'name' => 'Pay at the property',
        'about' => 'No online payment: guests pay when they arrive. You approve each booking, or switch on auto-confirm under Stay & policies.',
        'modes' => false,
        'manual' => true,
        'checkout' => true,
        'fields' => [
            'instructions' => ['label' => 'Note for guests', 'type' => 'textarea', 'maxlen' => 1000, 'help' => 'E.g. "Cash, card or bank transfer on arrival."'],
        ],
    ],
    'bank_transfer' => [
        'checkout' => true,
        'name' => 'Bank transfer',
        'about' => 'Guests transfer the deposit themselves; you confirm the booking when it arrives. These details are shown to guests.',
        'modes' => false,
        'manual' => true,
        'fields' => [
            'bank_name' => ['label' => 'Bank', 'required' => true, 'maxlen' => 100],
            'account_name' => ['label' => 'Account name', 'required' => true, 'maxlen' => 150],
            'account_number' => ['label' => 'Account number', 'required' => true, 'maxlen' => 40],
            'branch' => ['label' => 'Branch', 'maxlen' => 100],
            'swift' => ['label' => 'SWIFT code (for overseas guests)', 'maxlen' => 11],
            'instructions' => ['label' => 'Instructions for guests', 'type' => 'textarea', 'maxlen' => 2000, 'help' => 'E.g. "Send the slip to WhatsApp 077 123 4567 with your booking reference."'],
        ],
    ],
];

function gateway_secret_context(int $propertyId, string $provider): string { return "gateway:$provider:$propertyId"; }

// All gateway rows of a property (default: the dashboard's property), keyed by provider.
function property_gateways(?int $propertyId = null): array
{
    $out = [];
    foreach (rows('SELECT * FROM property_payment_gateways WHERE property_id = ? ORDER BY sort_order', [$propertyId ?? tenant_id()]) as $r) $out[$r['provider']] = $r;
    return $out;
}

function gateway_config(?array $row): array { return $row && $row['config'] ? (json_decode((string)$row['config'], true) ?: []) : []; }

// Decrypted secrets of one row. Only for server-side use (checkout, verifying notifications). Never display them.
function gateway_secrets(?array $row): array
{
    if (!$row || !$row['secrets']) return [];
    return json_decode((string)decrypt_secret($row['secrets'], gateway_secret_context((int)$row['property_id'], $row['provider'])), true) ?: [];
}

// Which secret fields have a saved value, without decrypting anything for display.
function gateway_saved_secret_keys(?array $row): array
{
    return $row && $row['secrets'] ? array_keys(gateway_secrets($row)) : [];
}

// Validates one gateway form. $in = ['config' => [...], 'secret' => [...], 'mode', 'is_enabled', 'clear_secrets'].
// Returns [row data for the DB, errors]. Blank secret inputs keep the saved value.
function validate_gateway(string $provider, array $in, ?array $existing, int $propertyId): array
{
    $g = PAYMENT_GATEWAYS[$provider];
    $errors = [];
    $config = [];
    $secrets = ($existing && empty($in['clear_secrets'])) ? gateway_secrets($existing) : [];
    $changedSecrets = [];
    foreach ($g['fields'] as $key => $f) {
        $isSecret = !empty($f['secret']);
        $raw = $isSecret ? ($in['secret'][$key] ?? '') : ($in['config'][$key] ?? '');
        if (!is_string($raw)) { $errors[$key] = 'Invalid value.'; continue; }
        $v = trim($raw);
        if ($v !== '') {
            if (mb_strlen($v) > ($f['maxlen'] ?? 255)) $errors[$key] = 'Too long.';
            elseif ($isSecret && preg_match('/\s/', $v)) $errors[$key] = 'Remove the spaces.';
            elseif (isset($f['pattern']) && !preg_match($f['pattern'], $v)) $errors[$key] = 'That doesn\'t look right. ' . ($f['help'] ?? '');
        }
        if ($isSecret) {
            if ($v !== '') { $secrets[$key] = $v; $changedSecrets[] = $key; }
        } else {
            $config[$key] = $v === '' ? null : $v;
        }
    }
    $enabled = in_array((string)($in['is_enabled'] ?? '0'), ['1', 'on'], true) ? 1 : 0;
    if ($enabled) {
        foreach ($g['fields'] as $key => $f) {
            if (empty($f['required']) || isset($errors[$key])) continue;
            $has = !empty($f['secret']) ? !empty($secrets[$key]) : ($config[$key] ?? null) !== null;
            if (!$has) $errors[$key] = 'Needed before you switch ' . $g['name'] . ' on.';
        }
    }
    $mode = $g['modes'] ? (string)($in['mode'] ?? 'sandbox') : 'live';
    if (!in_array($mode, ['sandbox', 'live'], true)) $errors['mode'] = 'Choose test or live.';
    // A test key in live mode (or the reverse) would take no real money, so refuse it.
    foreach ($g['fields'] as $key => $f) {
        $prefix = $f['mode_prefix'][$mode] ?? null;
        if ($prefix && !isset($errors[$key]) && !empty($secrets[$key]) && !str_starts_with($secrets[$key], $prefix)) {
            $errors[$key] = 'This key is for the other mode. ' . ($mode === 'live' ? 'Live' : 'Test') . " keys start with $prefix.";
        }
    }

    $row = [
        'config' => e_json(array_filter($config, fn($v) => $v !== null)),
        'secrets' => $secrets ? encrypt_secret(e_json($secrets), gateway_secret_context($propertyId, $provider)) : null,
        'mode' => $mode,
        'is_enabled' => $enabled,
        'updated_at' => now(),
    ];
    return [$row, $errors, $changedSecrets];
}

function enabled_gateway_names(array $gateways): array
{
    $names = [];
    foreach ($gateways as $p => $r) if ($r['is_enabled'] && isset(PAYMENT_GATEWAYS[$p])) $names[] = PAYMENT_GATEWAYS[$p]['name'] . (PAYMENT_GATEWAYS[$p]['modes'] && $r['mode'] === 'sandbox' ? ' (test)' : '');
    return $names;
}
