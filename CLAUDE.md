# Isthoppu — project rules (repo: tdd-booking)

Multi-tenant booking engine for villas, hotels and attractions, run by The Difference Digital (TDD).
The product name on every screen, email and PDF is the `BRAND` constant (lib/helpers.php). The Difference Digital is named only as the company that gets paid.
Never rename: statement numbers `TDD-ST-…`, iCal UIDs `tdd-…@thedifferencedigital.com`, cookies.
Platform: booking.thedifferencedigital.com (live) and booking-staging.thedifferencedigital.com (staging).
Properties can also use their own domain (book.clientsite.com → CNAME to the platform).

## Money
- Guest payments go to each property's **own** gateway accounts. TDD never holds guest money.
- A property can connect several gateways (`property_payment_gateways`, one row per provider): PayHere, payments.lk, WebXPay,
  Genie Business, Stripe, PayPal and manual bank transfer. The list and each gateway's fields live in
  `PAYMENT_GATEWAYS` (lib/payments.php). Guests pick from the enabled ones at checkout.
- TDD bills properties by monthly fee, commission or both (undecided). Every booking must record its value
  (`bookings.total`) and freeze the commission rate (`commission_rate_snapshot`).
- Money is `DECIMAL(12,2)`. Never use floats for stored amounts.
- Commission: website bookings by default, never OTA. A no-show counts what was kept; refunds reduce it (`commission_base_cents`).
  Statements are in the property's currency; a converted line keeps its `fx_rate`. Issued statements never change: later
  changes become credit/correction lines on the next one. A voided month is billed again only with "Create a new statement".
- A gateway payment gets its final status in the same transaction as its booking (`settle_payment_row`). Never mark one 'success' on its own.
- Refunds are only written down (`record_refund`); the property sends the money itself.

## Tenancy (most important rule)
- Every tenant-owned table has `property_id`, and **every query on it must filter by `property_id`**.
- Dashboard code uses the scoped helpers in `lib/tenancy.php` (`scoped_find`, `scoped_rows`, `scoped_update`,
  `scoped_insert`, `scoped_delete`, `scoped_count`) and `tenant_id()`. Don't hand-write queries on tenant
  tables in `pages/dashboard/` unless they include `property_id = tenant_id()`.
- New tenant tables: add `property_id`, an index starting with it, a `UNIQUE (property_id, id)` if other tables
  reference it, composite FKs `(property_id, x_id) → x (property_id, id)`, and add the name to `TENANT_TABLES`.
- The dashboard's property comes from the session and membership is re-checked on every request
  (`load_dashboard_context`). Never trust a `property_id` sent by the browser.
- Tenant resolution: verified `property_domains` row → that property; platform host + `/{slug}` → by slug;
  `/admin` = super admin; `/dashboard` = logged-in user's selected property. Custom domains only serve public pages.

## Roles
Super admin (`users.is_super_admin`) · per property: owner / manager / front_desk (`property_users.role`).
Permissions live in `ROLE_PERMS` (lib/tenancy.php) and are enforced in the route table (`perm`, `post_perm`).
front_desk can't change settings, payments or team. Only owners manage the team.

## Stack (matches difference-workflow)
- Plain PHP 8.1+ (no framework, no Composer), MySQL/MariaDB via PDO prepared statements, utf8mb4.
- `index.php` front controller; routes in `lib/http.php`; pages in `pages/`; shared code in `lib/`.
- Config in `.env` (never commit it). `.env.example` lists every key.
- Migrations: numbered SQL files in `migrations/`, run once each (`php bin/migrate.php`, or POST `/_system/migrate`
  with `X-System-Key` — the deploy does this). Never edit a migration that has run; add a new one.
- Stay dates are `DATE` (not DATETIME). Timestamps are DATETIME.
- Gateway secret keys are stored together as one JSON object encrypted with `encrypt_secret()` (AES-256-GCM,
  `APP_KEY`, bound to property + provider); read them only with `gateway_secrets()`. Never log, display or return them. Never change `APP_KEY` once secrets are saved.
- All forms POST with `csrf_field()`; the router checks CSRF centrally. Escape output with `h()`.
- Log meaningful actions with `log_activity()`; for edits add `'changes' => change_set($before, $after)`. Never put secrets or passwords in `meta`.
  Never update or delete entries (only `clean_activity_log`). To show a new action to owners, add it to `ACTIVITY_GROUPS`.

## Deploy
- Push to `staging` → tests → FTPS to booking-staging → migrations. Push to `main` → same for live.
- Secrets in GitHub: `STAGING_FTP_SERVER/USERNAME/PASSWORD`, `STAGING_SYSTEM_KEY`, and the same with `LIVE_`.
- Work goes to `staging` first. Only merge to `main` when the owner asks.

## Tests
- `php bin/test.php` (needs a MySQL database whose name ends in `_test`; it drops all its tables).
  Copy `.env.example` to `.env.testing` for local runs. CI runs them on every push.
- Any new dashboard feature needs a tenant-isolation test (user of property A can't read/change B).

## Design
Matches the isthoppu.lk website (its tokens are in isthoppu-site/assets/css/site.css):
- Deep green `#0B4D3B` (primary, headers; dark `#083A2D`), gold `#D9B37A` accent (main call-to-action, active states),
  ivory page `#F8F1E3`, ivory-dark `#EFE5D0` and green-tint `#E4ECE4` surfaces, ink `#1E1E1E`, muted `#55524B`.
- Poppins 400/500 only, self-hosted in `assets/fonts/` (no Google Fonts; CSP `font-src 'self'`). Headings 500, never heavy.
- Corners: 10px for buttons, inputs, tabs and badges (`--pill`), 16px for cards (`--r`). Flat ivory background.
- Variable names in app.css are kept (`--lime` now holds gold, `--mint` ivory-dark) so the rules didn't need rewriting.
- Mobile-first. A property's own `primary_color`/`secondary_color` replace the green/gold on its dashboard header
  and its public pages.

## Inventory, rates and calendar (Session 2)
- Rates come only from the price resolver in `lib/rates.php` (`rate_plan`, `nightly_rate`, `min_nights`):
  season ? (weekend night and weekend_rate set ? weekend_rate : nightly_rate) : room type base_rate.
  Minimum nights = the check-in night's season, else 1. Weekend nights: `properties.weekend_nights` (NULL = Fri + Sat).
- Seasons may not overlap for the same room type; an "all room types" season may not overlap any season (`validate_season`).
- Calendar = `availability_blocks`, one row per unit per night. Owners only add/remove `owner_block` / `maintenance`
  (`block_dates`, `unblock_dates`, all or nothing). `booked` and live `booking_hold` rows are never touched there.
  Expired holds count as free everywhere.
- Photos: `lib/photos.php`, stored in `storage/photos/p{id}/`, served by `/media/photos/{id}/{file}` (also on custom domains).
- Permissions: `inventory.edit` (rooms, rates, photos) = owner + manager; `calendar.edit` = all roles.

## Guest booking (Session 3)
- Public flow `pages/public/booking.php`: `/{slug}` (or a custom domain `/`) → search/results → `/details` → `/review/{manage_token}`.
- Availability: `lib/availability.php` (`free_units_by_type`). Whole-property room types (`includes_all_rooms`, e.g. Entire Villa)
  block every other unit and are blocked by any of them.
- Pricing: `lib/pricing.php` (`price_booking`), integer cents, service charge then VAT, deposit. Never trust browser prices.
- Holds: `create_hold()` in `lib/holds.php` — one transaction, property row locked, 15-minute `booking_hold` rows,
  UNIQUE(unit_id, date) as the backstop. `expire_holds()` runs from cron (`bin/expire_holds.php` or POST `/_system/expire-holds`).
- References `{CODE}-{YYMM}-{4}` without 0/O/1/I/L; `properties.code` (3–4 letters). `manage_token` for guest links.
- Embed widget: `/widget.js` + `/widget/{slug}.json`; snippet under Settings → Website widget.

## Payments, emails and bookings (Session 4)
- Gateways: `lib/gateways.php` (`PaymentGateway`: createCheckout / verifyNotification / getStatus). Checkout today: PayHere, payments.lk,
  pay at property, bank transfer (`'checkout' => true` in `PAYMENT_GATEWAYS`). `checkout_gateways()` = what the guest can pick;
  none → the review page shows the "Contact property" block.
- PayHere: hash and md5sig are built server-side only. `/payments/payhere/notify` (zone `webhook`, no CSRF) →
  `process_payhere_notification()`: md5sig with the property's own secret, idempotent on (provider, payment_id), raw payload kept
  (without md5sig), amount + currency checked. Late or mismatched payments become `payment_conflict` and alert owners + super admins.
  The return page only polls `/status/{token}`; it never confirms. `/cancel/{token}` releases the hold.
- payments.lk: `PaymentsLkGateway` makes a hosted checkout over the API (key + signing secret per property, key must match the mode).
  Webhook `/payments/payments-lk/{property id}/notify` → `process_payments_lk_event()`: HMAC over the raw body, 5-minute tolerance, mode and
  property checked; unknown references are acknowledged (the account may have other sales). A decline does NOT release the hold: the guest can
  retry and the same payment id can still succeed. The return page also reads the checkout from the API if the webhook is late.
  Both gateways end in `apply_gateway_payment()`. An interrupted payment (`payments.applied = 0`) is finished by the 5-minute job (`recover_unapplied_payments`).
- Booking life cycle lives in `lib/bookings.php` (`confirm_booking`, `choose_manual_payment`, `cancel_booking`, `release_booking`,
  `record_payment`, `create_manual_booking`). Confirming re-checks the units under a property lock.
- Pay at property: auto-confirm if `properties.auto_confirm_pay_at_property`, else `awaiting_approval`: held until `approval_expires_at` (`properties.approval_hours`, default 24, reminder half way; `expire_approvals`).
- Website holds are limited per email and per address (`too_many_holds`); staff bookings are not.
- Emails: `lib/emails.php` — every email goes to `email_log` first, is sent at once and retried by the cron (`retry_email_queue`).
  Confirmation emails attach the PDF voucher (`lib/pdf.php`, no library).
- Guest manage page `/manage/{token}` (voucher, online cancel until `guest_cancel_days` before check-in; refunds are manual).
- Dashboard Bookings (`bookings.manage`; price override needs `bookings.override`), super admin `/admin/bookings`, `/admin/payment-conflicts`.

## Reports and TDD billing (Session 5)
- Reports: `lib/reports.php` (`report_data`, `booking_revenue_rows`); `stats_daily` cache rebuilt by `bin/daily.php` and on booking/block changes.
- Billing: `lib/billing.php`. One live statement per property per month, in the property's currency (a monthly fee in LKR is converted). A booking is billed in its CHECK-OUT month
  at its `commission_rate_snapshot` (set at confirmation). Later cancellations, refunds and price changes → credit/correction on the next statement; bookings confirmed after their month was issued are added there too.
  Generating again is safe (drafts recalculated, issued never change). Numbers `TDD-ST-YYMM-####`.

## Promotions, guests and add-ons (Session 6)
- Pricing order (`price_booking`): nightly rates → extra adults/children/beds → discount (room total only) → add-ons →
  service charge on taxable amount → VAT → deposit. Seasons may override extra adult/child rates.
- Promotions: `lib/promos.php`. Kinds: code, early_bird, last_minute, long_stay; types percent / fixed / free_nights (cheapest nights free).
  No stacking: best single discount, unless `allow_deal_stacking` (then one code + the best automatic deal). Uses are
  `promotion_uses` (held → used on confirm, released on cancel/expiry); limits count only `used`.
- Ages: `validate_search` takes `ages[]`; ≤ infant_max_age = free infant, ≤ child_max_age = child, older = adult.
- Add-ons: `lib/addons.php`, 5 pricing types, info fields, lead hours (not enforced for owner/manual bookings), taxable flag.
  `booking_addons` rows are a price snapshot. Owners add/remove them on the booking page (`booking_addon_add/remove`, logged).
- Guest flow: rooms → `/extras` ("Enhance your stay", skipped when nothing to offer) → details → review (promo code box).
- Dashboard: `/dashboard/promotions` (uses, discount, revenue), `/dashboard/addons`, `/dashboard/addons/schedule`.

## Guest site: languages, currency, SEO, media (Session 7)
- UI text: `t('English text', ['n' => 3])` / `tn()`; translations in `lang/source.tsv` → `php bin/lang_build.php` → `lang/{de,fr,ru,zh}.php`.
  Missing strings show English. Language: ?lang= (cookie) → cookie → Accept-Language, limited to `properties.languages`.
- Property content: `translations` table, `tr()` / `tr_row()` with English fallback; dashboard Settings → Translations
  (Auto-translate uses OPENAI_API_KEY and never saves without the owner pressing Save).
- `bookings.lang` = the guest's language: guest emails use it (`with_lang`), owner emails always English. Vouchers: de/fr, else English (PDF font).
- Currency: display only (`lib/currency.php`, `exchange_rates`, refreshed by `bin/daily.php`). Guests are always charged in the property currency.
- SEO (`lib/seo.php`): canonical prefers the custom domain, hreflang per language, OG/Twitter, JSON-LD (LodgingBusiness/Hotel, HotelRoom + Offer),
  `/sitemap.xml` + `/robots.txt` per domain (platform: `/{slug}/sitemap.xml`), noindex on results/checkout/manage pages.
  Room pages `/rooms/{slug}`. Analytics: per-property GA4 + Meta Pixel; purchase fires once per booking (`claim_purchase_event`).
- Photos: 40 per room type, 80 in the gallery, categories, bulk upload with progress, lightbox; videos via `video_embed_url` (YouTube/Vimeo).

## OTA sync over iCal (Session 8)
- `lib/ical.php`. One `calendar_connections` row per unit + channel (import URL encrypted with `encrypt_secret`, context `ical:import:{pid}`;
  never shown back). Import: `ical_sync_connection()` → `external_events` (upsert by connection + UID, removed when gone from the feed) →
  `ical_rebuild_unit()` rewrites that unit's `ota_block` rows (`availability_blocks.external_event_id`). Our `tdd-…@thedifferencedigital.com`
  UIDs are ignored (loop prevention). Booked/held nights are never overwritten: they become `ical_conflicts` (red alert on Overview and
  Channels, email to owners + super admins + contact). An OTA "Not available" event lying inside one of our bookings is our echo, not a conflict.
- Fetch: http/https only, public IPs only (pinned with CURLOPT_RESOLVE), 20 s, 2 MB, max 3 redirects re-checked. Errors keep the last good data;
  the 3rd failure in a row emails. Cron every 15 min: `bin/ical_sync.php` or POST `/_system/ical-sync`.
- Export `/ical/{export_token}.ics` (48 hex, regenerate on Channels): bookings, live holds, owner blocks, maintenance, and other channels'
  imports (`properties.ical_export_other_channels`), never the same channel. All-day, "Not available", no prices or guest data, 5-min cache.
- Convert an OTA block into a booking: `ical_convert_event()` → source `ota` + `bookings.ota_channel`, paid, counts in revenue; plans'
  `commission_sources` can never include `ota`. Plain OTA blocks count as occupied nights (`stats_daily.ota_nights`) when
  `properties.report_ota_blocks_occupied`.

## Operations (Phase 1)
- Feature flags: `FEATURES` in `lib/features.php`, switched on /admin/features (off, chosen properties, everyone). Every new feature starts behind one:
  route option `'feature' => 'name'`, or `feature_on('name', $propertyId)`. First one: `owner_activity_log` → `/dashboard/activity` (perm `activity.view`).
- Jobs run through `track_job()` (`lib/health.php`), recorded in `job_runs`. Put new work in a `$step(...)` so one failure never stops the rest; new jobs go in `JOBS`.
- `/admin/health` = `health_checks()`; a "bad" check emails super admins once, then daily (`send_health_alerts`). Public `/_system/health` answers 200 ok or 503 problem,
  nothing else, for an outside uptime monitor.

## Money and setup (Phase 2)
- Payment checks: `lib/reconcile.php`. `recon_find()` lists problems, `reconcile_property()` saves them in `reconciliation_items` (nightly, or "Check now").
  It only records: no money moves, and no screen may suggest that we hold or refund it. `/admin/payment-checks`; owners behind `payment_checks`.
- Statement payments: `record_statement_payment()` (part payments, `statement_payments`); `statement_balance()` is the one place that works out what is left or due now.
  A statement that received money can't be voided. Reminders at 1, 7 and 21 days late (`send_statement_reminders`, feature `statement_reminders`).
- Disputes: `lib/disputes.php`, feature `commission_disputes`. One per statement line. An agreed credit becomes a `dispute` line on the next statement in
  `generate_statement`; later booking changes take agreed credits into account. A disputed amount is not chased while the dispute is open.
- Setup guide: `lib/onboarding.php`, feature `setup_guide`, `/dashboard/setup`. Steps are worked out from real data and link to the normal screens. A draft property's
  team can open `/{slug}` as a private preview (`property_preview`); bookings made there have `is_test = 1`: never billed, cancelled by `go_live()`.
  Signing in opens the guide first while steps are left ("Go to the dashboard for now" = until the next sign-in). Online card payments is a step
  that can wait ("Later"); pay at property and bank transfer are enough to go live. Each enabled online gateway adds a required step `pay_{provider}`: one applied, successful payment on a test booking. This is how a property's own gateway gets tested.
- Demo: `lib/demo.php`, `/admin/demo`, public `/demo` (off until switched on). `properties.is_demo` = no online gateways, emails, search, totals or statements;
  `users.is_demo` = view-only (POSTs are refused in the router) and limited to demo properties. `reset_demo_property()` refuses any property that isn't a demo.
  New platform-wide totals, emails or payment code must leave out `is_demo`.

## Pilot (Phase 3)
- Deleting a property: `delete_property()`, super admin, typed address. Only when `delete_property_problem()` is null (not live, not the demo, no real bookings,
  no issued statements). Empties every table with `property_id` except `activity_logs`, in one transaction.
- Invite and set-password links open a person's whole account on every property: only email them (`send_invite`) or show them to super admins, never to a property's team. A new login email counts only after `/confirm-email` (signed in, link sent to the new address).
- Two-step sign-in: `lib/twostep.php`, `/account/two-step`, for anyone, off until they set it up. Every way to sign in goes through `begin_login()`; never call
  `login_user()` from a page (the demo login is the one exception). App codes and recovery codes work once; secret encrypted, recovery codes hashed. Lost phone and codes: `php bin/two_step_off.php EMAIL`.
- Booking pace: `save_booking_pace()` writes `booking_pace_daily` every night after the stats. It can't be rebuilt, so never clean it up or change old days. No screen uses it yet.

## Not built yet
Online checkout for WebXPay, Genie, Stripe and PayPal; automatic refunds; OTA channel-manager APIs (only iCal).

## Guest growth (Phase 4)
- `lib/guests.php`. Guest records: `guests` (one per property + lowercased email; the same person at two properties = two records), `bookings.guest_id` set by `guest_link()` in `create_hold`. Screens behind `guest_crm`; notes in `guest_notes`.
- Guest emails (`guest_messages`): before arrival, balance, after stay; each switched on per property at Settings → Guest emails. `send_guest_messages()` (5-minute job) writes the text at sending time, claims each (booking, kind) once in `guest_message_log`, skips test, OTA and email-less bookings. After-stay emails carry `/unsubscribe/{token}`; booking emails are never stopped by it.
- Enquiries and quotes (`enquiries`): form on the booking page (hidden field + 3 an hour per address, 5 a day per email). A quote reserves nothing; `accept_quote()` holds rooms like any website booking, then sets the quoted total (`override_reason` "Quote #id"). Ended or withdrawn quotes can't be booked.
- Checkout recovery (`checkout_recovery`): unticked box on details → `recovery_consent`. One email 30 min–24 h after the hold expired, never if they booked since or got one in 7 days; the link reruns the search.

## Daily operations (Phase 5)
- Booking changes: `lib/changes.php`. `apply_booking_change()` = one transaction, property locked; the booking's own nights are released only inside it, so a failed change rolls back with the old nights still held. Same unit kept when free. Price = today's rates for the new nights, the booking's own tax rates and promotion (as on its booking day), add-ons unchanged; staff may agree a different total (`bookings.override`, reason). Every change writes `booking_revisions`. Confirmed and checked-in only (checked-in: check-out date only); never OTA. Billing needs nothing: a later difference is a correction line.
  Staff page `/dashboard/bookings/{id}/change` (feature `booking_changes`). Guests ask on `/manage/{token}` (feature `guest_change_requests`): same room types, one open request, max 5, nothing reserved; approving re-checks and applies.
- Housekeeping: `lib/housekeeping.php`, `/dashboard/housekeeping` (feature `housekeeping`). Role `housekeeping` (perm `housekeeping.view` only) is limited by the router to `HOUSEKEEPING_ROLE_PAGES`: no guest names, contacts or money anywhere on that page. Check-out → room dirty + task; nightly step adds tasks for today's departures. A repair can take a room out of use only through `block_dates()`, which refuses booked nights.
- Support tickets: `lib/support.php`, `/dashboard/support` (owner/manager, `support.use`), `/admin/support`. Text only, no uploads. Internal notes (`internal = 1`) never reach a property page or email.

## Scale (Phase 6)
- Insights: `lib/analytics.php`, `/dashboard/reports/insights` (feature `advanced_analytics`, `reports.view`). Pace reads `booking_pace_daily` (missing history = "not known yet", never 0). Forecast = on the books + last year's pickup from the same point, only when last year's month had ≥ `FORECAST_MIN_NIGHTS`. Website funnel: `funnel_count()` → `funnel_daily` (bots, previews, demos and test bookings skipped). OTA income is only known for converted reservations.
- Combined reports: `/account/portfolio` (feature `portfolio_reports`). `portfolio_properties()` = the user's own memberships whose role has `reports.view`, nothing else. Totals per currency, never across. Property groups (`organisations`, `properties.organisation_id`, `/admin/organisations`) only label properties for filtering; they never grant access (no `organisation_users` on purpose).

## Differentiators (Phase 7)
- `lib/differentiators.php`. Extras after booking (feature `addon_upsell`): add-ons with `offer_after_booking` show on `/manage/{token}`; the guest only asks (`addon_orders`), staff accept on the booking page (`decide_addon_order` → `booking_addon_add` at the price the guest saw) or decline. Nothing is charged online: the extra joins the balance, so the payment checks still expect deposit or full total only. Never offered on OTA bookings. `addons.min_nights` limits by stay length everywhere. Results per add-on on `/dashboard/addons`.
- Channel manager groundwork (feature `channel_manager`): `channel_mappings` (room type → provider room/rate ID), `channel_outbox` (pending availability/rate ranges, merged per provider + kind + room type, only for mapped rooms, pruned after 30 days), `bookings.external_provider` + `external_booking_id`, and the `ChannelProvider` interface. No provider is implemented: nothing is sent, iCal is still the only sync and is **not real-time**. Page `/dashboard/channels/manager`.
- Online check-in (feature `digital_checkin`): arrival time + names only (`guest_registrations`, `registration_guests`), on `/manage/{token}` until the arrival day. No documents or ID numbers until a legal review. Names deleted `REGISTRATION_KEEP_DAYS` (30) after check-out by the nightly job. Never put names in activity `meta`.

## Self sign-up
- `lib/signup.php`, `/join` (feature `self_signup`, platform-wide: open only when "On for everyone"). Creates a **draft** property (slug and 3-letter code from the name), its owner with no password, and a 7-day set-password email; the setup guide opens at first sign-in. A draft can't take real bookings or be billed, so nothing goes live without the setup guide.
- An email that already has an account never gets a property attached from the public form: the address gets a "you already have an account" email, and the page shows the same "check your email" answer either way.
- Bot field `website`, limits per hashed address (3/hour, 10/day) and 100 a day platform-wide. Every attempt is a `signups` row; super admins see `/admin/signups` (resend link) and get an email per sign-up.

## WordPress plugin
- Source `wordpress/isthoppu-booking/` (not deployed, blocked in .htaccess); download `assets/downloads/isthoppu-booking.zip`, linked on Settings → Website widget.
- Shortcodes `[isthoppu_search]`, `[isthoppu_button]`, `[isthoppu_link]` print `<script type="text/plain" data-property=…>` markers that the normal `/widget.js` (enqueued in the footer) turns into the widget. Settings → Isthoppu holds the property address and the Isthoppu address (default https://app.isthoppu.lk).
- After changing the plugin, bump the version in the header, the constant and readme.txt's Stable tag, then rebuild the zip (folder `isthoppu-booking/` inside). A test fails when the zip is out of date.

## Growth and owner tools (Phase 8)
All in `lib/growth.php`, each behind its own flag (all off), settings on Settings → "Reviews & offers" (`/dashboard/settings/growth`, 404 when none is on).
- Review requests (`review_requests`): `properties.review_url` (https only). After-stay email and manage page link to `/thanks/{manage_token}` → 302 to the review site, first click saved in `bookings.review_clicked_at`. Never test or OTA bookings.
- Book-direct badge (`direct_perks`): `direct_badge` + up to 4 `direct_perks` lines on the booking page hero.
- Returning guests (`returning_guests`): promotion kind `returning`; `is_returning_guest()` = an ended, non-OTA, non-test stay at the same property with the same email.
- Price suggestions (`price_suggestions`): `/dashboard/rates/suggestions`, read-only advice from occupancy of the next 8 weeks. Never changes rates by itself.
- Experiences (`experiences`): `addons.category` + supplier name/phone/email. The supplier mailto never includes guest contact details.
- Bank slips (`payment_slips`): guests upload on `/manage/{token}` (`payment_slips`, files in `storage/slips/p{id}/`, type read from the bytes, 5 MB, 5 per booking). Served only to the property's staff (`/dashboard/bookings/{id}/slips/{slip}`). Accepting records a `bank_transfer` payment once; the money is in the property's own account, never ours.
- Gift vouchers (`gift_vouchers`): `gift_vouchers` + `gift_voucher_uses`, codes unique per property, `/dashboard/vouchers`. Sold and paid outside the system (the property takes the money); redeeming records payment method `gift_voucher`. `MANUAL_ENTRY_METHODS` is what staff can type in by hand.
- Google (`google_links`): opt-in `properties.google_listing`, gaps checklist, hotel list feed `/google/hotels.xml`. Free booking links need Isthoppu to be an approved Google connectivity partner first; until then nothing appears on Google and no screen may say it does.
- Owner phone app (`owner_app`): `/app.webmanifest`, `/sw.js`, `/dashboard/today`. The service worker keeps only the offline page and static files; never cache dashboard pages or guest data. No push notifications yet.
- Sinhala and Tamil (`local_languages`): columns `si`, `ta` in `lang/source.tsv`. `languages_for($pid)` hides them where the flag is off. Vouchers stay English (PDF font).
