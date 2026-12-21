<?php
declare(strict_types=1);

/* Phase 8: guest growth extras. Each part sits behind its own feature flag. */

/** The Settings → Reviews & offers tab shows when any Phase 8 setting on it is switched on for the property. */
function growth_settings_on(int $pid): bool
{
    foreach (GROWTH_SETTING_FEATURES as $f) if (feature_on($f, $pid)) return true;
    return false;
}

const GROWTH_SETTING_FEATURES = ['review_requests'];

/* ======================= Review requests (feature review_requests) ======================= */

/** True when this property asks guests for reviews: feature on and a review link saved. */
function review_ready(array $p): bool
{
    return feature_on('review_requests', (int)$p['id']) && valid_review_url((string)($p['review_url'] ?? ''));
}

/** Only https links, so a review button can never run script or point at a local address. */
function valid_review_url(string $u): bool
{
    if ($u === '' || strlen($u) > 255 || !filter_var($u, FILTER_VALIDATE_URL)) return false;
    $parts = parse_url($u);
    return ($parts['scheme'] ?? '') === 'https' && !empty($parts['host']) && str_contains($parts['host'], '.');
}

/** A booking can be asked for a review once the guest has checked out (or the stay has ended). Never test or OTA bookings. */
function review_can_ask(array $p, array $b): bool
{
    if (!review_ready($p) || $b['is_test'] || $b['source'] === 'ota') return false;
    if ($b['status'] === 'checked_out') return true;
    return in_array($b['status'], ['confirmed', 'checked_in'], true) && $b['check_out'] <= property_today($p);
}

/** Our own link (counts the click, then sends the guest to the review site). */
function review_link(array $p, array $b): string { return guest_url($p, '/thanks/' . $b['manage_token']); }

/** Records the first click and returns where to send the guest, or null. */
function review_click(array $p, array $b): ?string
{
    if (!review_can_ask($p, $b)) return null;
    q('UPDATE bookings SET review_clicked_at = ? WHERE id = ? AND property_id = ? AND review_clicked_at IS NULL', [now(), $b['id'], $p['id']]);
    return (string)$p['review_url'];
}

/** [asked, clicked] for the last 90 days: stays that ended, and how many guests opened the review link. */
function review_stats(int $pid): array
{
    $since = date('Y-m-d', strtotime('-90 days'));
    $r = row("SELECT COUNT(*) AS asked, SUM(review_clicked_at IS NOT NULL) AS clicked FROM bookings WHERE property_id = ? AND is_test = 0 AND source <> 'ota'
        AND status IN ('confirmed', 'checked_in', 'checked_out') AND check_out >= ? AND check_out <= ?", [$pid, $since, date('Y-m-d')]);
    return [(int)($r['asked'] ?? 0), (int)($r['clicked'] ?? 0)];
}

/* ======================= Settings → Reviews & offers ======================= */

/** The property fields on the Reviews & offers tab, only for features that are on. */
function growth_setting_fields(int $pid): array
{
    $f = [];
    if (feature_on('review_requests', $pid)) {
        $f['review_url'] = ['label' => 'Review link', 'maxlen' => 255, 'placeholder' => 'https://g.page/r/…/review',
            'help' => 'Google: Google Business Profile → "Ask for reviews" → copy the link. TripAdvisor or another site works too. Must start with https://.'];
    }
    return $f;
}

function validate_growth_settings(array $v, array $fields): array
{
    $e = [];
    if (isset($fields['review_url']) && $v['review_url'] !== '' && !valid_review_url($v['review_url'])) $e['review_url'] = 'Paste the full link, starting with https://.';
    return $e;
}
