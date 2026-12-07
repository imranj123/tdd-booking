<?php
declare(strict_types=1);

// Encryption at rest for secrets (PayHere merchant secret).
// AES-256-GCM via OpenSSL (always available on cPanel PHP). The "context" is bound in as
// additional authenticated data, so a ciphertext copied to another property won't decrypt.
// Format: "v1:" . base64(iv[12] . tag[16] . ciphertext)

function app_key(): string
{
    $k = (string)env('APP_KEY', '');
    if (str_starts_with($k, 'base64:')) $k = (string)base64_decode(substr($k, 7), true);
    if (strlen($k) !== 32) throw new RuntimeException('APP_KEY is missing or invalid. Generate one with: php bin/key.php');
    return $k;
}

function encrypt_secret(string $plain, string $context): string
{
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, $iv, $tag, $context, 16);
    if ($cipher === false) throw new RuntimeException('Encryption failed.');
    return 'v1:' . base64_encode($iv . $tag . $cipher);
}

function decrypt_secret(?string $stored, string $context): ?string
{
    if ($stored === null || $stored === '') return null;
    if (!str_starts_with($stored, 'v1:')) throw new RuntimeException('Unknown secret format.');
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) throw new RuntimeException('Secret is damaged.');
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $context);
    if ($plain === false) throw new RuntimeException('Secret could not be decrypted (wrong APP_KEY or wrong property).');
    return $plain;
}

function payhere_secret_context(int $propertyId): string { return 'payhere:' . $propertyId; }
