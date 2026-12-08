# TDD Booking

Multi-tenant booking engine for villas, hotels and attractions, by The Difference Digital.
Plain PHP 8.1+ and MySQL, the same setup as difference-workflow. Project rules are in `CLAUDE.md`.

| | Branch | Address |
|---|---|---|
| Staging | `staging` | https://booking-staging.thedifferencedigital.com |
| Live | `main` | https://booking.thedifferencedigital.com |

## Server setup (once per environment)

1. **cPanel → Domains**: create the subdomain. **SSL/TLS Status**: run AutoSSL.
2. **MultiPHP Manager**: PHP 8.2 or 8.3 with `pdo_mysql`, `mbstring` and `openssl`.
3. **MySQL Database Wizard**: a database and user with All privileges.
4. **FTP Accounts**: an account whose **Directory is the subdomain's folder**.
5. **GitHub → Settings → Secrets → Actions**: `STAGING_FTP_SERVER`, `STAGING_FTP_USERNAME`, `STAGING_FTP_PASSWORD`,
   `STAGING_SYSTEM_KEY` (or the `LIVE_` versions).
6. **File Manager**: in the subdomain folder create `.env` from `.env.example`. Fill in `APP_URL`, the `DB_*` values,
   and `APP_KEY` + `SYSTEM_KEY` from `php bin/key.php`. `SYSTEM_KEY` must match the GitHub secret.
   For email, create a mailbox in cPanel and set `MAIL_DRIVER=smtp` and the `MAIL_*` values.
7. Push to the branch. GitHub runs the tests, uploads the files and runs the database migrations.
8. First time only, create the logins (passwords are printed once, in your terminal):

   ```
   curl -X POST -H "X-System-Key: <SYSTEM_KEY>" -d "admin_email=you@example.com&demo=1" https://booking-staging.thedifferencedigital.com/_system/seed
   ```
   `demo=1` adds the Serendib Hills Villa demo property (ignored on live).

## Custom domains for a property

1. Super admin → Domains → add `book.clientsite.com` to the property.
2. The client adds a DNS record: **CNAME** `book` → `booking.thedifferencedigital.com`.
3. cPanel → Domains: add `book.clientsite.com` as an alias of the booking site, then run AutoSSL.
4. Domains → **Check DNS**, then **Mark verified** and set SSL to active.

## Local development

```
cp .env.example .env              # fill in a local MySQL database, APP_URL=http://localhost:8000, PLATFORM_HOSTS=localhost
php bin/key.php                   # paste into .env
php bin/migrate.php
php bin/seed.php --admin-email=you@example.com
php -S localhost:8000 index.php
```

Tests: create a database ending in `_test`, put its details in `.env.testing`, then `php bin/test.php`.
