<?php
declare(strict_types=1);

// Room and gallery photos are public (they appear on the booking page). Only files of a known photo row are served.
$pid = (int)$params['pid'];
$rel = 'photos/p' . $pid . '/' . $params['file'];
$known = val('SELECT id FROM room_type_photos WHERE property_id = ? AND (path = ? OR thumb_path = ?) LIMIT 1', [$pid, $rel, $rel])
    ?: val('SELECT id FROM property_photos WHERE property_id = ? AND (path = ? OR thumb_path = ?) LIMIT 1', [$pid, $rel, $rel])
    ?: val('SELECT id FROM addons WHERE property_id = ? AND photo_path = ? LIMIT 1', [$pid, $rel]);
$file = storage_path() . '/' . $rel;
if (!$known || !is_file($file)) abort(404);
$type = ['webp' => 'image/webp', 'jpg' => 'image/jpeg', 'png' => 'image/png'][pathinfo($file, PATHINFO_EXTENSION)];
throw new Halt(200, (string)file_get_contents($file), ['Content-Type' => $type, 'Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
