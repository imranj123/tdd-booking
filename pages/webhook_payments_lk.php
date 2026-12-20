<?php
declare(strict_types=1);

// POST /payments/payments-lk/{property id}/notify — payments.lk signed webhook (no CSRF, no session).
// The signature covers the exact bytes of the body, so it is read raw.
[$status, $text] = process_payments_lk_event((int)$params['id'], raw_body(), (string)($_SERVER['HTTP_PAYMENTS_SIGNATURE'] ?? ''));
throw new Halt($status, $text . "\n", ['Content-Type' => 'text/plain; charset=utf-8']);
