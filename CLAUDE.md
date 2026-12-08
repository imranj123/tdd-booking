# TDD Booking — project rules

Multi-tenant booking engine for villas, hotels and attractions, run by The Difference Digital (TDD).
Platform: booking.thedifferencedigital.com (live) and booking-staging.thedifferencedigital.com (staging).
Properties can also use their own domain (book.clientsite.com → CNAME to the platform).

## Money
- Guest payments go to each property's **own** gateway accounts. TDD never holds guest money.
- A property can connect several gateways (`property_payment_gateways`, one row per provider): PayHere, WebXPay,
  Genie Business, Stripe, PayPal and manual bank transfer. The list and each gateway's fields live in
  `PAYMENT_GATEWAYS` (lib/payments.php). Guests pick from the enabled ones at checkout.
- TDD bills properties by monthly fee, commission or both (undecided). Every booking must record its value
  (`bookings.total`) and freeze the commission rate (`commission_rate_snapshot`).
- Money is `DECIMAL(12,2)`. Never use floats for stored amounts.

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
- Log meaningful actions with `log_activity()`. Never put secrets or passwords in `meta`.

## Deploy
- Push to `staging` → tests → FTPS to booking-staging → migrations. Push to `main` → same for live.
- Secrets in GitHub: `STAGING_FTP_SERVER/USERNAME/PASSWORD`, `STAGING_SYSTEM_KEY`, and the same with `LIVE_`.
- Work goes to `staging` first. Only merge to `main` when the owner asks.

## Tests
- `php bin/test.php` (needs a MySQL database whose name ends in `_test`; it drops all its tables).
  Copy `.env.example` to `.env.testing` for local runs. CI runs them on every push.
- Any new dashboard feature needs a tenant-isolation test (user of property A can't read/change B).

## Design
Theme for every screen, including the future guest booking pages:
- Deep forest green `#0E4A2F` (primary, headers), lime `#D4F26A` (accent: main call-to-action, active nav pill),
  pale green surfaces `#F4F7F1` / `#EAF2E3`, white rounded cards (18px radius), pill-shaped buttons, tabs and badges.
- Plus Jakarta Sans; headings heavy (800) with tight letter-spacing.
- Mobile-first. A property's own `primary_color`/`secondary_color` replace the green/lime on its dashboard header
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

## Not built yet (later sessions)
Guest booking flow, availability engine, pricing totals, holds, gateway checkout and payment notifications, bookings screen.
