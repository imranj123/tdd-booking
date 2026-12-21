<?php
declare(strict_types=1);

// Public widget settings for one property (used by /widget.js on the client's website).
$p = property_for_slug((string)$params['slug']);
if (!$p) throw new Halt(404, '{"error":"not_found"}', ['Content-Type' => 'application/json', 'Access-Control-Allow-Origin' => '*']);
$brand = safe_color($p['primary_color'], TDD_COLOR);
set_lang(resolve_lang($p, ['lang' => (string)query('lang')]));
$data = ['lang' => lang(), 'labels' => ['check_in' => t('Check-in'), 'check_out' => t('Check-out'), 'adults' => t('Adults'), 'children' => t('Children'), 'search' => t('Check availability'), 'book' => t('Book now')],
    'name' => $p['name'], 'url' => app_url('/' . $p['slug']), 'primary' => $brand, 'ink' => contrast_ink($brand),
    'accent' => safe_color($p['secondary_color'], TDD_ACCENT), 'today' => property_today($p), 'max_nights' => MAX_STAY_NIGHTS,
    'popup' => feature_on('widget_popup', (int)$p['id']), 'close' => t('Close'), 'loading' => t('Loading…'), 'slow' => t('Taking a while?'), 'newtab' => t('Continue in a new tab')];
throw new Halt(200, e_json($data), ['Content-Type' => 'application/json', 'Access-Control-Allow-Origin' => '*', 'Cache-Control' => 'public, max-age=300']);
