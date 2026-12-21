=== Isthoppu Booking ===
Contributors: isthoppu
Tags: booking, hotel, villa, availability, reservations
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add your Isthoppu booking search bar, "Book now" button or booking link to your WordPress site.

== Description ==

For properties that take direct bookings with Isthoppu. Guests search on your site and book on your Isthoppu booking page.
Payments go to the property's own payment accounts; this plugin never handles payments or guest details.

Shortcodes:

* `[isthoppu_search]` – search bar with dates, guests and a "Check availability" button.
* `[isthoppu_button label="Book now"]` – a single button.
* `[isthoppu_link]Book your stay[/isthoppu_link]` – a plain link.

Options: `new_tab="yes"`, `property="address"`, `lang="de"`.

== Installation ==

1. Plugins → Add New → Upload Plugin, choose isthoppu-booking.zip, Install, Activate.
2. Settings → Isthoppu: enter your property address (from your Isthoppu dashboard: Settings → Website widget) and save.
3. Add a shortcode to any page, post or Shortcode block.

== External services ==

This plugin loads the booking widget script from your Isthoppu address (https://app.isthoppu.lk by default) on pages that use a shortcode,
and that script fetches your property's public name, colours and booking link. No visitor data is sent by the plugin itself.

== Changelog ==

= 1.0.0 =
* First release: search bar, button and link shortcodes, settings page.
