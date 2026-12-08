<?php
declare(strict_types=1);

$p = row('SELECT logo_path FROM properties WHERE id = ?', [(int)$params['id']]);
$path = $p && $p['logo_path'] && preg_match('#^logos/[a-z0-9.-]+$#', $p['logo_path']) ? storage_path() . '/' . $p['logo_path'] : null;
if (!$path || !is_file($path)) abort(404);
$type = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($path, PATHINFO_EXTENSION)] ?? null;
if (!$type) abort(404);
throw new Halt(200, (string)file_get_contents($path), ['Content-Type' => $type, 'Cache-Control' => 'public, max-age=31536000, immutable']);
