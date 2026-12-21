<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

require __DIR__ . '/env.php';
load_env(getenv('APP_ENV_FILE') ?: APP_ROOT . '/.env');

date_default_timezone_set(env('APP_TIMEZONE', 'Asia/Colombo'));
mb_internal_encoding('UTF-8');

require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/crypto.php';
require __DIR__ . '/activity.php';
require __DIR__ . '/features.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/tenancy.php';
require __DIR__ . '/mailer.php';
require __DIR__ . '/forms.php';
require __DIR__ . '/properties.php';
require __DIR__ . '/payments.php';
require __DIR__ . '/rates.php';
require __DIR__ . '/inventory.php';
require __DIR__ . '/calendar.php';
require __DIR__ . '/photos.php';
require __DIR__ . '/countries.php';
require __DIR__ . '/i18n.php';
require __DIR__ . '/currency.php';
require __DIR__ . '/availability.php';
require __DIR__ . '/pricing.php';
require __DIR__ . '/promos.php';
require __DIR__ . '/addons.php';
require __DIR__ . '/holds.php';
require __DIR__ . '/pdf.php';
require __DIR__ . '/gateways.php';
require __DIR__ . '/bookings.php';
require __DIR__ . '/emails.php';
require __DIR__ . '/reports.php';
require __DIR__ . '/billing.php';
require __DIR__ . '/disputes.php';
require __DIR__ . '/reconcile.php';
require __DIR__ . '/onboarding.php';
require __DIR__ . '/guests.php';
require __DIR__ . '/changes.php';
require __DIR__ . '/housekeeping.php';
require __DIR__ . '/support.php';
require __DIR__ . '/differentiators.php';
require __DIR__ . '/signup.php';
require __DIR__ . '/analytics.php';
require __DIR__ . '/seo.php';
require __DIR__ . '/ical.php';
require __DIR__ . '/health.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/http.php';
require __DIR__ . '/migrator.php';
require __DIR__ . '/twostep.php';
require __DIR__ . '/seed.php';
require __DIR__ . '/demo.php';
