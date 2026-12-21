<?php
/**
 * Plugin Name:       Isthoppu Booking
 * Plugin URI:        https://isthoppu.lk/
 * Description:       Adds your Isthoppu booking search bar, "Book now" button or booking link to any page, post or widget area with a shortcode.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Isthoppu
 * Author URI:        https://isthoppu.lk/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       isthoppu-booking
 */

defined('ABSPATH') || exit;

const ISTHOPPU_BOOKING_VERSION = '1.0.0';
const ISTHOPPU_BOOKING_OPTION = 'isthoppu_booking';
const ISTHOPPU_BOOKING_DEFAULT_ORIGIN = 'https://app.isthoppu.lk';

/** Saved settings with defaults: property address (slug) and the Isthoppu address. */
function isthoppu_booking_settings(): array
{
    $saved = get_option(ISTHOPPU_BOOKING_OPTION, []);
    $saved = is_array($saved) ? $saved : [];
    return [
        'property' => isset($saved['property']) ? (string)$saved['property'] : '',
        'origin' => !empty($saved['origin']) ? (string)$saved['origin'] : ISTHOPPU_BOOKING_DEFAULT_ORIGIN,
    ];
}

function isthoppu_booking_clean_slug($value): string
{
    $value = strtolower(trim((string)$value));
    // Accept a pasted booking link too: https://app.isthoppu.lk/galkissa → galkissa
    if (strpos($value, '/') !== false) {
        $path = (string)wp_parse_url($value, PHP_URL_PATH);
        $value = trim($path !== '' ? $path : $value, '/');
        $parts = explode('/', $value);
        $value = (string)end($parts);
    }
    return preg_match('/^[a-z0-9-]{1,80}$/', $value) ? $value : '';
}

function isthoppu_booking_clean_origin($value): string
{
    $value = untrailingslashit(trim((string)$value));
    $parts = wp_parse_url($value);
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || !empty($parts['path']) || !empty($parts['query'])) {
        return ISTHOPPU_BOOKING_DEFAULT_ORIGIN;
    }
    return 'https://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
}

/* ---------- Settings → Isthoppu ---------- */

add_action('admin_init', function () {
    register_setting('isthoppu_booking', ISTHOPPU_BOOKING_OPTION, [
        'type' => 'array',
        'sanitize_callback' => function ($input) {
            $input = is_array($input) ? $input : [];
            $slug = isthoppu_booking_clean_slug($input['property'] ?? '');
            if ($slug === '' && !empty($input['property'])) {
                add_settings_error(ISTHOPPU_BOOKING_OPTION, 'isthoppu_property', __('That property address is not valid. Use the part after the last / in your booking link, for example "galkissa".', 'isthoppu-booking'));
            }
            return ['property' => $slug, 'origin' => isthoppu_booking_clean_origin($input['origin'] ?? '')];
        },
        'default' => [],
    ]);
});

add_action('admin_menu', function () {
    add_options_page(__('Isthoppu Booking', 'isthoppu-booking'), __('Isthoppu', 'isthoppu-booking'), 'manage_options', 'isthoppu-booking', 'isthoppu_booking_settings_page');
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function (array $links): array {
    array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=isthoppu-booking')) . '">' . esc_html__('Settings', 'isthoppu-booking') . '</a>');
    return $links;
});

function isthoppu_booking_settings_page(): void
{
    if (!current_user_can('manage_options')) return;
    $s = isthoppu_booking_settings();
    $name = ISTHOPPU_BOOKING_OPTION;
    ?>
    <div class="wrap">
      <h1><?php esc_html_e('Isthoppu Booking', 'isthoppu-booking'); ?></h1>
      <p><?php esc_html_e('Connect this website to your Isthoppu booking page. Guests search here and book on Isthoppu; payments go to your own payment accounts as set up in your Isthoppu dashboard.', 'isthoppu-booking'); ?></p>
      <?php settings_errors(ISTHOPPU_BOOKING_OPTION); ?>
      <form method="post" action="options.php">
        <?php settings_fields('isthoppu_booking'); ?>
        <table class="form-table" role="presentation">
          <tr>
            <th scope="row"><label for="isthoppu-property"><?php esc_html_e('Property address', 'isthoppu-booking'); ?></label></th>
            <td>
              <input type="text" id="isthoppu-property" class="regular-text" name="<?php echo esc_attr($name); ?>[property]" value="<?php echo esc_attr($s['property']); ?>" placeholder="galkissa">
              <p class="description"><?php esc_html_e('In your Isthoppu dashboard: Settings → Website widget. It is the last part of your direct link, or paste the whole link.', 'isthoppu-booking'); ?></p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="isthoppu-origin"><?php esc_html_e('Isthoppu address', 'isthoppu-booking'); ?></label></th>
            <td>
              <input type="url" id="isthoppu-origin" class="regular-text" name="<?php echo esc_attr($name); ?>[origin]" value="<?php echo esc_attr($s['origin']); ?>">
              <p class="description"><?php esc_html_e('Leave as it is unless Isthoppu support asks you to change it.', 'isthoppu-booking'); ?></p>
            </td>
          </tr>
        </table>
        <?php submit_button(); ?>
      </form>

      <h2><?php esc_html_e('Add it to your site', 'isthoppu-booking'); ?></h2>
      <p><?php esc_html_e('Paste one of these into a page, post or a Shortcode block. In widget areas, use a Shortcode block or a Text widget.', 'isthoppu-booking'); ?></p>
      <table class="widefat striped" style="max-width:900px">
        <tbody>
          <tr><td><code>[isthoppu_search]</code></td><td><?php esc_html_e('Search bar with dates, guests and a "Check availability" button.', 'isthoppu-booking'); ?></td></tr>
          <tr><td><code>[isthoppu_button label="Book now"]</code></td><td><?php esc_html_e('A single button that opens your booking page.', 'isthoppu-booking'); ?></td></tr>
          <tr><td><code>[isthoppu_link]Book your stay[/isthoppu_link]</code></td><td><?php esc_html_e('A plain text link to your booking page.', 'isthoppu-booking'); ?></td></tr>
        </tbody>
      </table>
      <p class="description"><?php esc_html_e('Options for all three: new_tab="yes" opens the booking page in a new tab; property="other-address" shows a different property. lang="de" sets the language of the search bar (default: your site\'s language).', 'isthoppu-booking'); ?></p>
    </div>
    <?php
}

/* ---------- Shortcodes ---------- */

/** Resolves the property for one shortcode; '' when none is set. */
function isthoppu_booking_property(array $atts): string
{
    $slug = isthoppu_booking_clean_slug($atts['property'] ?? '');
    return $slug !== '' ? $slug : isthoppu_booking_settings()['property'];
}

function isthoppu_booking_missing(): string
{
    // Only editors see the hint; visitors see nothing.
    if (!current_user_can('edit_posts')) return '';
    return '<p style="padding:8px 12px;border:1px dashed #b32d2e;color:#b32d2e">' . esc_html__('Isthoppu Booking: set your property address in Settings → Isthoppu.', 'isthoppu-booking') . '</p>';
}

function isthoppu_booking_yes($v): bool
{
    return in_array(strtolower((string)$v), ['1', 'yes', 'true', 'on'], true);
}

/** A marker the Isthoppu widget script replaces with the search bar or button (it looks for script[data-property]). */
function isthoppu_booking_marker(string $slug, string $mode, array $atts): string
{
    $attrs = ['type' => 'text/plain', 'class' => 'isthoppu-booking', 'data-property' => $slug];
    if ($mode === 'button') $attrs['data-mode'] = 'button';
    if (($atts['label'] ?? '') !== '') $attrs['data-label'] = sanitize_text_field($atts['label']);
    if (isthoppu_booking_yes($atts['new_tab'] ?? '')) $attrs['data-target'] = '_blank';
    $lang = strtolower(substr(preg_replace('/[^A-Za-z]/', '', (string)($atts['lang'] ?? '')), 0, 2));
    if ($lang !== '') $attrs['data-lang'] = $lang;
    $html = '<script';
    foreach ($attrs as $k => $v) $html .= ' ' . $k . '="' . esc_attr($v) . '"';
    $html .= '></script>';
    isthoppu_booking_enqueue();
    return $html;
}

function isthoppu_booking_enqueue(): void
{
    $src = isthoppu_booking_settings()['origin'] . '/widget.js';
    // In the footer, so every marker on the page exists when it runs.
    wp_enqueue_script('isthoppu-booking-widget', $src, [], ISTHOPPU_BOOKING_VERSION, true);
}

add_shortcode('isthoppu_search', function ($atts) {
    $atts = shortcode_atts(['property' => '', 'label' => '', 'new_tab' => '', 'lang' => ''], (array)$atts, 'isthoppu_search');
    $slug = isthoppu_booking_property($atts);
    return $slug === '' ? isthoppu_booking_missing() : isthoppu_booking_marker($slug, 'inline', $atts);
});

add_shortcode('isthoppu_button', function ($atts) {
    $atts = shortcode_atts(['property' => '', 'label' => 'Book now', 'new_tab' => '', 'lang' => ''], (array)$atts, 'isthoppu_button');
    $slug = isthoppu_booking_property($atts);
    return $slug === '' ? isthoppu_booking_missing() : isthoppu_booking_marker($slug, 'button', $atts);
});

add_shortcode('isthoppu_link', function ($atts, $content = '') {
    $atts = shortcode_atts(['property' => '', 'new_tab' => ''], (array)$atts, 'isthoppu_link');
    $slug = isthoppu_booking_property($atts);
    if ($slug === '') return isthoppu_booking_missing();
    $url = isthoppu_booking_settings()['origin'] . '/' . $slug;
    $text = trim(wp_strip_all_tags((string)$content)) !== '' ? wp_strip_all_tags((string)$content) : __('Book your stay', 'isthoppu-booking');
    $target = isthoppu_booking_yes($atts['new_tab']) ? ' target="_blank" rel="noopener"' : '';
    return '<a class="isthoppu-booking-link" href="' . esc_url($url) . '"' . $target . '>' . esc_html($text) . '</a>';
});

// Shortcodes also work in classic Text widgets.
add_filter('widget_text', 'do_shortcode');
