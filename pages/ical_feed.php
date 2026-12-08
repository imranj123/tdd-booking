<?php
declare(strict_types=1);

// GET /ical/{export_token}.ics: the export feed OTAs read. No login (the token is the secret); dates only, no prices or guest details.
$conn = row('SELECT * FROM calendar_connections WHERE export_token = ?', [(string)$params['token']]);
if (!$conn || !hash_equals($conn['export_token'], (string)$params['token'])) {
    throw new Halt(404, "Not found\n", ['Content-Type' => 'text/plain; charset=utf-8', 'X-Robots-Tag' => 'noindex']);
}
throw new Halt(200, ical_export($conn), ['Content-Type' => 'text/calendar; charset=utf-8', 'Cache-Control' => 'public, max-age=300',
    'Content-Disposition' => 'inline; filename="calendar.ics"', 'X-Robots-Tag' => 'noindex']);
