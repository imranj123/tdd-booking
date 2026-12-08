<?php
declare(strict_types=1);

// POST /payments/payhere/notify — PayHere server-to-server notification (no CSRF, no session).
// Trust comes only from md5sig with the property's own merchant secret (process_payhere_notification).
[$status, $text] = process_payhere_notification($_POST);
throw new Halt($status, $text . "\n", ['Content-Type' => 'text/plain; charset=utf-8']);
