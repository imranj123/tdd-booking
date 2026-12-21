<?php
declare(strict_types=1);

// Shows one bank slip to staff of the booking's own property. Slips live outside the web folder and are never cached or public.
$pid = tenant_id();
$s = scoped_rows('payment_slips', 'id = ? AND booking_id = ?', [(int)$params['slip'], (int)$params['id']])[0] ?? null;
$file = $s ? storage_path() . '/' . $s['path'] : '';
if (!$s || !str_starts_with($s['path'], 'slips/p' . $pid . '/') || !is_file($file)) abort(404);
throw new Halt(200, (string)file_get_contents($file), ['Content-Type' => $s['mime'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
    'Content-Disposition' => 'inline; filename="slip-' . (int)$s['id'] . '.' . SLIP_TYPES[$s['mime']] . '"', 'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox"]);
