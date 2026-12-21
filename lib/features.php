<?php
declare(strict_types=1);

// Feature flags. A new feature starts off, is switched on for chosen properties, then for everyone.
// Off always wins, so a feature can be stopped everywhere at once. Check on the server: route option
// 'feature' or feature_on(); hiding a menu link is not enough. Remove a flag once its feature is on for everyone.
const FEATURES = [
    'owner_activity_log' => ['name' => 'Activity log for owners', 'about' => 'Owners and managers can see who changed what on their own property.'],
    'setup_guide' => ['name' => 'Setup guide', 'about' => 'New properties get a step by step guide, a private preview of their booking page for a test booking, and a "ready to go live" button.'],
    'payment_checks' => ['name' => 'Payment checks for owners', 'about' => 'Owners and managers see payments that need attention: not confirmed, wrong amount, chargebacks, cancelled with money kept.'],
    'commission_disputes' => ['name' => 'Commission disputes', 'about' => 'Owners and managers can question a line on a statement. An agreed credit goes on the next statement.'],
    'advanced_analytics' => ['name' => 'Insights', 'about' => 'Booking pace, website conversion, direct against OTA and a forecast under Reports → Insights. Conversion counting starts when it is switched on.'],
    'portfolio_reports' => ['name' => 'Combined reports', 'about' => 'People on several properties see them side by side at /account/portfolio. Only properties where they can see reports.'],
    'booking_changes' => ['name' => 'Change bookings', 'about' => 'Staff can move a booking to new dates, guests or rooms, with the price worked out again.'],
    'guest_change_requests' => ['name' => 'Guest change requests', 'about' => 'Guests ask for new dates on their booking page; staff approve or decline.'],
    'housekeeping' => ['name' => 'Housekeeping', 'about' => 'Cleaning status, tasks and repairs, and a Housekeeping role that sees no guest details.'],
    'support_tickets' => ['name' => 'Support tickets', 'about' => 'Properties ask the platform team for help from the dashboard.'],
    'guest_messages' => ['name' => 'Automatic guest emails', 'about' => 'Before-arrival, balance and after-stay emails, each switched on by the property under Settings → Guest emails.'],
    'guest_crm' => ['name' => 'Guest records', 'about' => 'A Guests page: each guest\'s stays, spend and private team notes.'],
    'enquiries' => ['name' => 'Enquiries and quotes', 'about' => 'A question form on the booking page, and quotes guests can book at the agreed price.'],
    'checkout_recovery' => ['name' => 'Unfinished booking email', 'about' => 'Guests who tick the box get one email with a link back if they leave before paying.'],
    'self_signup' => ['name' => 'Sign-up page', 'about' => 'Anyone can list a property at /join: a private draft property, its owner, and a set-password email; the setup guide opens at first sign-in. Only "On for everyone" opens the page.'],
    'addon_upsell' => ['name' => 'Extras after booking', 'about' => 'Guests can ask for extras on their booking page. Staff accept or decline; nothing is charged online. Add-ons also get a minimum stay and results per add-on.'],
    'channel_manager' => ['name' => 'Channel manager groundwork', 'about' => 'Room mappings for a future channel manager, and a list of rate and availability changes waiting to be sent. Nothing is sent yet: iCal is still the only sync.'],
    'digital_checkin' => ['name' => 'Online check-in', 'about' => 'Guests give their arrival time and the names of everyone staying before they arrive. No ID documents. Names are deleted 30 days after check-out.'],
    'review_requests' => ['name' => 'Review requests', 'about' => 'After the stay, guests get a "Leave a review" button (after-stay email and booking page) that opens the property\'s own Google or TripAdvisor review link. Clicks are counted.'],
    'direct_perks' => ['name' => '"Best price here" badge', 'about' => 'Properties set their own badge text and up to four reasons to book direct (free breakfast, late check-out…), shown at the top of their booking page.'],
    'returning_guests' => ['name' => 'Returning-guest offers', 'about' => 'A promotion kind applied automatically when the guest\'s email already had a stay at this property that has ended (never OTA or test bookings).'],
    'price_suggestions' => ['name' => 'Price suggestions', 'about' => 'Rates → Suggestions: for the next 8 weeks, how full each room type is and a suggested price up or down. Suggestions only; rates never change by themselves.'],
    'experiences' => ['name' => 'Experiences and transfers', 'about' => 'Add-ons can be shown as Experiences or Transfers and carry a supplier contact; the add-on schedule shows the supplier with a ready email. Guests still pay the property; it settles with its suppliers.'],
    'payment_slips' => ['name' => 'Bank transfer slips', 'about' => 'Guests who chose bank transfer upload a photo or PDF of their slip on their booking page. Staff check their own bank and accept it (records the payment) or decline it. Files are private.'],
    'gift_vouchers' => ['name' => 'Gift vouchers', 'about' => 'Properties sell vouchers (they take the money themselves), email them with a code, and use them on bookings as a payment. Balance and expiry are tracked.'],
    'google_links' => ['name' => 'Google booking links (preparation)', 'about' => 'Owners opt in and see what is missing; ready properties go in the hotel list feed at /google/hotels.xml. Free booking links appear on Google only after Isthoppu is approved as a connectivity partner.'],
    'owner_app' => ['name' => 'Owner phone app', 'about' => 'The dashboard can be added to the phone home screen (app icon, full screen) and opens on a Today page: arrivals, departures, requests and extras. Nothing about guests is stored on the phone.'],
    'local_languages' => ['name' => 'Sinhala and Tamil', 'about' => 'Adds සිංහල and தமிழ் to the guest booking pages and guest emails. Owners tick them on Settings → Website; their own room and policy text is translated on Settings → Translations.'],
    'widget_popup' => ['name' => 'Booking pop-up in the widget', 'about' => 'With data-target="popup" the website widget opens the booking page in an animated pop-up on the property\'s own website. Payment still opens in the full window. Without this switch the same snippet opens a new tab.'],
    'statement_reminders' => ['name' => 'Overdue statement emails', 'about' => 'Owners get up to three emails (1, 7 and 21 days late) about a statement that is not paid.'],
];
const FEATURE_MODES = ['off' => 'Off for everyone', 'selected' => 'On for chosen properties', 'on' => 'On for everyone'];

function feature_mode(string $feature): string
{
    if (!isset(FEATURES[$feature])) throw new LogicException("Unknown feature: $feature");
    return (string)(val('SELECT mode FROM feature_flags WHERE name = ?', [$feature]) ?? 'off');
}

function feature_on(string $feature, int $propertyId): bool
{
    $mode = feature_mode($feature);
    if ($mode !== 'selected') return $mode === 'on';
    return (bool)val('SELECT 1 FROM property_features WHERE property_id = ? AND feature = ?', [$propertyId, $feature]);
}

function feature_properties(string $feature): array
{
    return array_map('intval', array_column(rows('SELECT property_id FROM property_features WHERE feature = ? ORDER BY property_id', [$feature]), 'property_id'));
}

// Saves the mode and the list of chosen properties (kept while the mode is off or on, so going back is easy).
function save_feature(string $feature, string $mode, array $propertyIds): void
{
    if (!isset(FEATURES[$feature], FEATURE_MODES[$mode])) throw new InvalidArgumentException('Unknown feature or mode.');
    $known = array_map('intval', array_column(rows('SELECT id FROM properties'), 'id'));
    $want = array_values(array_intersect($known, array_map('intval', $propertyIds)));
    $have = feature_properties($feature);
    $before = feature_mode($feature);
    db()->beginTransaction();
    try {
        q('INSERT INTO feature_flags (name, mode, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE mode = VALUES(mode), updated_at = VALUES(updated_at)', [$feature, $mode, now()]);
        if ($before !== $mode) log_activity('feature.mode_changed', ['meta' => ['feature' => $feature, 'from' => $before, 'to' => $mode]]);
        foreach (array_diff($want, $have) as $pid) {
            insert('property_features', ['property_id' => $pid, 'feature' => $feature, 'created_at' => now()]);
            log_activity('feature.property_added', ['property_id' => $pid, 'meta' => ['feature' => $feature]]);
        }
        foreach (array_diff($have, $want) as $pid) {
            q('DELETE FROM property_features WHERE property_id = ? AND feature = ?', [$pid, $feature]);
            log_activity('feature.property_removed', ['property_id' => $pid, 'meta' => ['feature' => $feature]]);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}
