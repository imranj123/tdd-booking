<?php
declare(strict_types=1);
// Prints fresh values for APP_KEY and SYSTEM_KEY. Paste them into .env (never commit them).
if (PHP_SAPI !== 'cli') exit;
echo 'APP_KEY=base64:' . base64_encode(random_bytes(32)) . PHP_EOL;
echo 'SYSTEM_KEY=' . bin2hex(random_bytes(32)) . PHP_EOL;
