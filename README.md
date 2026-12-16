# BookBoost

**BookBoost** is an editorial book discovery and promotion platform pairing a **Laravel 13** JSON API with a **Vue 3 + Tailwind CSS** single-page application (SPA), **Chart.js** (`vue-chartjs`) analytics, **Stripe** test-mode payments, **Brevo** transactional & bulk campaign emails, and **Redis** (`Memurai` / `predis`) caching, sessions, and queues.

---

## What BookBoost Does

### For Readers (Public Pages)
- **Home (`/`):** Showcases actively promoted **Featured Books** (with genre badges) and lets visitors subscribe to the editorial newsletter. Re-subscribing an `unsubscribed` address reactivates it cleanly while preserving `bounced` protection so hard-bounced addresses never re-enter the send pool.
- **Books Catalog (`/books`):** Displays all `published` books with genre badges, live 300 ms debounced search (by title, description, author name, or genre), and pagination. Actively promoted books always rise to the top.
- **Book Detail (`/books/:publicToken`):** Shows cover art, genre badge, list price (including `$0.00` free titles), synopsis, author bio, featured window status, and an **Inquire about this title** link—using opaque 24-character `public_token` route keys instead of sequential numeric IDs.
- **Contact (`/contact`):** Sends reader/author messages via dual-bucket rate-limited public forms.
- **One-Click Unsubscribe (`/unsubscribe/:token`):** Public opt-out confirmation page backed by each subscriber's 24-character `unsubscribe_token`, supporting campaign delivery attribution (`?delivery=`) so readers can opt out in one click without logging in.

### For Authors (Author Dashboard)
- **Register & Log In (`/register`, `/login`):** Cookie-based **Laravel Sanctum** SPA auth (with automatic CSRF refresh); public registration always assigns the `author` role.
- **Manage Books (`/author/books`, `/author/books/create`, `/author/books/:publicToken/edit`):** Authors create, edit, publish/draft, upload JPEG/PNG/WebP covers (`<= 2 MB`), select a **mandatory Admin-managed Genre**, and optionally price books at **`$0.00`**. Active, scheduled, pending, or cooldown-locked books enforce a **Promotion Edit Lock** preventing incompatible genre switches, raising prices above `$0.00` during a *Perma Free* booking, or moving a promoted title back to `draft`.
- **Book-First Promotion Checkout (`/author/promote`):** Authors pick one of their published books first (`?book={public_token}`), check live server-side eligibility, select an eligible fixed-rule promotion plan and valid start date from `@vuepic/vue-datepicker`, and complete **Stripe** test-mode checkout:
  1. **Pillowtalkbooks** — `$19.00` for `1` day · Romance books only · Any day · 30-day per-book cooldown
  2. **13 Horror Street** — `$29.00` for `1` day · Horror books only · Any day · 30-day per-book cooldown
  3. **Momma Says Read** — `$25.00` for `1` day · Children's books only · Mondays only (`ISO weekday 1`) · 30-day cooldown
  4. **Perma Free** — `$15.00` for `1` day · All genres · Free (`$0.00`) books only · Tuesdays only (`ISO weekday 2`) · 30-day cooldown
- **Cooldown & Pending Order Protection (`/author/promotions`):** Each book allows at most one active/scheduled promotion within any 30-day window (measured from promotion `start_date`). Re-initiating checkout or clicking *Change plan, book, or date* automatically cancels superseded `pending` orders (and `PENDING_CHECKOUT_TTL_MINUTES`, default `30` min) inside a locked DB transaction.

### For Admins (Admin Dashboard)
- **Overview (`/admin`):** Platform KPIs across authors, orders, inquiries, and subscribers, plus live **unread post-run Campaign Alerts**.
- **Campaigns BI & Analytics (`/admin/campaigns`):** Full Power BI-style campaign analytics and operations workspace:
  - **Slicers & KPIs:** Preset (`7d`, `30d`, `90d`) & custom date pickers, `Run Type` (`All`, `Daily Midnight`, `Test Batches`), `Campaign` selector, and 6 KPI cards (`Sent & Delivery %`, `Open Rate %`, `Interested Click %`, `Proceeded Rate %`, `Ignored Rate %`, `Opt-Out / Bounced %`) + live Subscriber Pool Health strip (`subscribed`, `unsubscribed`, `bounced`).
  - **Interactive Delivery Pipeline Flow Chart:** Stage-by-stage visual funnel (`Eligible Readers -> Queued -> Sent -> Opened -> Interested -> Proceeded` plus drop-off branches `Failed / Bounced`, `Ignored`, `Unsubscribed`). Clicking any stage cross-filters the Per-Reader Deliveries drill-down table.
  - **Chart.js Visualizations (`vue-chartjs`):** Multi-series *Daily Trajectory* Line chart, *Queue Health* Bar chart, and *Audience Response* Doughnut chart.
  - **Campaign Run Log, Retry & Test Runner:** Click any daily/test run to inspect per-reader delivery timestamps, search emails, filter engagement states, click **Retry Failed** to re-queue failed jobs onto Redis, trigger an isolated **Run Test Batch** (`test` run with explicit test emails or subscriber sample cap without blocking tonight's `00:00` production run), mark post-run alerts read, and download **formula-safe CSV exports** (`summary` and `deliveries`).
- **Genres (`/admin/genres`):** Create, toggle active status, rename, and delete book genres dynamically (protected against deleting genres in active use by books or promotion plans).
- **Authors (`/admin/authors`), Orders (`/admin/orders`), Inquiries (`/admin/inquiries`), & Subscribers (`/admin/subscribers`):** Monitor authors with book counts, track Stripe promotion orders, send Brevo email replies logged in `admin_action_logs` (`409 Conflict` duplicate-reply guard, `502` on provider failure), and inspect subscriber eligibility statuses (`Subscribed`, `Unsubscribed`, `Bounced`).

---

## Architecture & Key Optimizations

BookBoost is built for high throughput, low memory/CPU overhead, and strict security invariants:

1. **Dedicated Redis Campaign Queue (`campaigns` vs `default`):**
   - `SendDailyPromotionalCampaignCommand` (`campaigns:send-daily`) runs via `routes/console.php` daily at `00:00` (`CAMPAIGN_TIMEZONE`, default `UTC`) with `withoutOverlapping()`.
   - `DispatchDailyPromotionalCampaignAction` streams subscribed readers via `chunkById(250)` (`O(1)` PHP memory), bulk-inserts `daily_campaign_deliveries` using `insertOrIgnore` (`UNIQUE(campaign_id, subscriber_id)`), and dispatches `Bus::batch` chunks of `250` `SendCampaignDeliveryJob` jobs onto the **`campaigns`** Redis queue—keeping `default` queue transactional checkout receipts (`SendPromotionConfirmedEmailJob`) completely unblocked.
   - `DailyCampaign` uses `unique_daily_key` (`daily:YYYY-MM-DD` for daily runs; `NULL` for `'test'` batches), guaranteeing at most one scheduled production run per day while allowing unlimited isolated Admin test runs.
2. **Pre-Rendered Reusable Blade Templates (`DailyPromotionTemplateRenderer`):**
   - Renders [daily-promotion.blade.php](file:///d:/xampp/htdocs/bookboost/resources/views/emails/daily-promotion.blade.php) and [daily-promotion-text.blade.php](file:///d:/xampp/htdocs/bookboost/resources/views/emails/daily-promotion-text.blade.php) **once per campaign** (featuring up to 4 active promoted books or latest published titles) and substitutes `__OPEN_PIXEL_URL__`, `__CTA_CATALOG_URL__`, `__UNSUBSCRIBE_URL__`, and `__BOOK_URL_0..3__` in memory via `strtr()`—eliminating thousands of repeated Blade compilations.
3. **Atomic Worker Claims, Safe Rate Throttling & Error Classification (`SendCampaignDeliveryJob`):**
   - Claims each delivery with an atomic SQL conditional update (`WHERE id = ? AND status = 'pending'`) before calling Brevo, eliminating duplicate sends across retries or concurrent workers.
   - Uses non-blocking `Redis::throttle('brevo-campaign')` paired with `retryUntil()` (2 hours) and DB-backed `$delivery->attempts` counting so throttle `release(1)` waits never hit Laravel's `MaxAttemptsExceededException` on multi-thousand-reader batches, plus a `failed()` hook preventing orphaned `pending`/`processing` rows.
   - Classifies Brevo responses distinctly: `429`/`5xx`/`ConnectionException` (`BrevoTransientException` -> `[15, 60, 180]`s backoff), `400` (`BrevoRecipientBounceException` -> immediate fail + marks subscriber `bounced`), and `401`/`403`/`404`/missing key (`BrevoPermanentException` -> fails delivery without blacklisting valid subscribers, allowing **Retry Failed** recovery).
4. **Full Reader Engagement Funnel + Brevo Webhook Reconciliation:**
   - **Opened:** `GET /api/public/campaigns/track/open/{deliveryToken}` returns a 43-byte transparent `GIF89a` pixel (`Cache-Control: no-store`, `nosniff`), idempotently recording `opened_at` & `open_count`, reinforced by Brevo `opened`/`unique_opened` webhooks.
   - **Interested:** `GET /api/public/campaigns/track/click/{deliveryToken}?target=...` enforces a strict internal relative path allowlist (`/books`, `/books/{24-char-token}`, `/contact`) against open redirects, records `clicked_at` (backfilling `opened_at`), and passes `?bb_dt={token}`.
   - **Proceeded:** Vue Router persists `bb_dt` in `sessionStorage` and emits `POST /api/public/campaigns/track/proceed` once when a reader views a `BookDetailView` or submits a `ContactView` inquiry (landing on `/books` alone counts strictly as `Interested`).
   - **Ignored:** Derived accurately via SQL (`status = 'sent' AND opened_at IS NULL AND clicked_at IS NULL AND unsubscribed_at IS NULL`).
   - **Post-Run Notifications:** `FinalizeDailyCampaignJob` recomputes authoritative totals inside `lockForUpdate()`, creates one `admin_notifications` alert, and dispatches `SendAdminCampaignSummaryNotificationJob` on `default` to email all admins.
5. **Bounded SQL BI Analytics, Streaming CSV Exports & Private Covers:**
   - `CampaignAnalyticsService` computes KPIs, time-series arrays, pipeline stages, and subscriber health via two bounded aggregate SQL queries (`5` queries across `30` campaigns in tests).
   - `AdminCampaignController::exportDeliveries` streams via `chunkById(500)` inside `response()->streamDownload(...)`, and `CsvSanitizer` prefixes cells matching `=`, `+`, `-`, `@`, `\t`, `\r` (even after leading control chars/spaces) with `'`.
   - Precomputed `promotion_ends_at`, composite indexes (`subscribers_status_id_idx`, `campaign_deliveries_unique`, `campaign_deliveries_status_idx`, `campaign_deliveries_engagement_idx`, `promotion_orders_status_dates_idx`, `promotion_orders_book_status_end_idx`), versioned `PublicCatalogCache` Redis invalidation, `ETag`/`304` + `COVER_SERVE_DRIVER` (`php` | `x-accel` | `x-sendfile`) cover streaming, NAT-safe dual-bucket rate limits, and fully responsive `lg:` card-to-table Vue views (`375px` mobile, `768px` tablet, `1440px` desktop).

### Verified Performance Benchmarks (`bookboost_test`)

Measured via `CampaignBenchmarkTest`:
- **5,000-Subscriber Dispatch (`DispatchDailyPromotionalCampaignAction`, chunk size 250):** `~3.1–3.5 s` (`3126–3457 ms`), **`74` SQL queries**, **`4.00 MB` peak PHP memory delta**.
- **30-Campaign BI Analytics Aggregation (`GET /api/admin/campaigns/analytics`):** **`27–30 ms`**, **`5` SQL queries**.
- **600-Delivery Streaming CSV Export (`GET /api/admin/campaigns/{campaign}/export/deliveries`):** **`5` SQL queries**, **`0.00–2.00 MB` peak memory delta**.

---

## Local Setup Instructions

### Prerequisites
- **PHP 8.3+** (`D:\wamp64\bin\php\php8.3.14\php.exe` on this workspace) with `curl`, `gd`, `mbstring`, `openssl`, `pdo_mysql`, and `fileinfo` extensions (ensure `php.ini` configures `curl.cainfo` / `openssl.cafile` with an up-to-date CA bundle on Windows for outbound Stripe/Brevo HTTPS calls).
- **Composer** (`D:\pixelforge\composer.phar` or global `composer`)
- **Node.js 18+ and npm** (use `npm.cmd` on Windows PowerShell)
- **MariaDB / MySQL** (e.g. `127.0.0.1:3307` or `3306`)
- **Redis** (on Windows: **Memurai Developer 4.1.2+** running on `127.0.0.1:6379` via `predis/predis`)

### 1. Install Dependencies
```bash
composer install
npm install
```
*(Windows PowerShell with local binaries:)*
```powershell
D:\wamp64\bin\php\php8.3.14\php.exe D:\pixelforge\composer.phar install
npm.cmd install
```

### 2. Create Databases
```sql
CREATE DATABASE bookboost CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE bookboost_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### 3. Configure `.env` and `.env.testing`
```bash
cp .env.example .env
php artisan key:generate
```

Update `.env` (keep all real secrets out of Git):
```env
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3307
DB_DATABASE=bookboost
DB_USERNAME=root
DB_PASSWORD=

SESSION_DRIVER=redis
CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_DB=0
REDIS_CACHE_DB=1

SANCTUM_EXPIRATION=1440
COVER_SERVE_DRIVER=php
COVER_X_ACCEL_PREFIX=/_internal_covers
COVER_PUBLIC_MAX_AGE=86400
PENDING_CHECKOUT_TTL_MINUTES=30

CAMPAIGN_QUEUE=campaigns
CAMPAIGN_TIMEZONE=UTC
CAMPAIGN_SCHEDULE_TIME=00:00
CAMPAIGN_CHUNK_SIZE=250
CAMPAIGN_RATE_LIMIT_PER_SEC=20
CAMPAIGN_THROTTLE_ENABLED=true
CAMPAIGN_DEFAULT_TEST_LIMIT=10

RATE_LIMIT_AUTH=20
RATE_LIMIT_AUTH_IP=60
RATE_LIMIT_PUBLIC_FORMS=15
RATE_LIMIT_PUBLIC_FORMS_IP=60
RATE_LIMIT_CHECKOUT=15

MAIL_FROM_ADDRESS="your-verified-sender@example.com"
MAIL_FROM_NAME="BookBoost"
BREVO_API_KEY=<your-brevo-api-key>
BREVO_WEBHOOK_SECRET=<your-brevo-webhook-secret>

STRIPE_KEY=<your-stripe-publishable-key>
STRIPE_SECRET=<your-stripe-secret-key>
STRIPE_WEBHOOK_SECRET=<your-stripe-webhook-secret>
```

Configure `.env.testing` for `bookboost_test` with `APP_ENV=testing`, `DB_DATABASE=bookboost_test`, `QUEUE_CONNECTION=sync` (Redis queue tests explicitly target `redis` DB `1`), `REDIS_DB=1`, `REDIS_CACHE_DB=2`, and `REDIS_PREFIX=bookboost_test_` so automated tests never touch dev sessions or cache.

---

## Essential Commands Reference

### Database Migrations & Seeding (Forward-Only)
> Never run `migrate:refresh`, `migrate:reset`, `migrate:rollback`, or `db:wipe` on shared/dev databases.
```powershell
# Run migrations on development and isolated test databases
D:\wamp64\bin\php\php8.3.14\php.exe artisan migrate --force
D:\wamp64\bin\php\php8.3.14\php.exe artisan migrate --env=testing --force

# Seed idempotent genres, 4 promotion plans, 6 sample books, authors, admin, and initial promotions
D:\wamp64\bin\php\php8.3.14\php.exe artisan db:seed
```

### Frontend Build & Local Development Servers
```powershell
# Production Vite bundle (needed for compiled manifest & SecurityHeaders tests)
npm.cmd run build

# Development Vite HMR server (remove/stop before running SecurityHeadersAndRoleMiddlewareTest if public/hot exists)
npm.cmd run dev -- --host 127.0.0.1

# Start Laravel HTTP server
D:\wamp64\bin\php\php8.3.14\php.exe artisan serve --host=127.0.0.1 --port=8000
```

### Redis Queue Workers & Daily Campaign Scheduler
```powershell
# Start Redis worker draining both dedicated bulk campaigns queue and high-priority default receipts queue
D:\wamp64\bin\php\php8.3.14\php.exe artisan queue:work redis --queue=campaigns,default --tries=3 --sleep=1

# Verify scheduled midnight cron registration
D:\wamp64\bin\php\php8.3.14\php.exe artisan schedule:list

# Run Laravel scheduler loop locally (triggers campaigns:send-daily at configured 00:00)
D:\wamp64\bin\php\php8.3.14\php.exe artisan schedule:work

# Run scheduled jobs once manually (cron target in production)
D:\wamp64\bin\php\php8.3.14\php.exe artisan schedule:run

# Launch an isolated CLI test campaign (does NOT block tonight's 00:00 daily run)
D:\wamp64\bin\php\php8.3.14\php.exe artisan campaigns:send-daily --test --limit=10

# Launch or re-queue a specific date's daily campaign (--sync executes dispatch synchronously)
D:\wamp64\bin\php\php8.3.14\php.exe artisan campaigns:send-daily --date=2026-12-16 --limit=5000
```

### Verification, Code Style & Benchmarks
```powershell
# Code style audit (Laravel Pint)
D:\wamp64\bin\php\php8.3.14\php.exe vendor/bin/pint --test

# Full PHP Pest suite (203 tests across Unit, Feature, Performance Benchmarks, and Security/Penetration)
D:\wamp64\bin\php\php8.3.14\php.exe artisan test

# Targeted campaign suites
D:\wamp64\bin\php\php8.3.14\php.exe artisan test tests/Feature/Campaigns
D:\wamp64\bin\php\php8.3.14\php.exe artisan test tests/Feature/Performance/CampaignBenchmarkTest.php
D:\wamp64\bin\php\php8.3.14\php.exe artisan test tests/Feature/Security/CampaignSecurityTest.php

# Frontend Node unit, responsiveness, and structural wiring suites (41 tests)
node --test tests/Unit/Frontend/*.test.mjs
```

---

## Production Deployment Checklist (Nginx + PHP-FPM + Redis + Supervisor)

1. **Build & Optimize Caches:**
   ```bash
   npm run build
   php artisan migrate --force
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
2. **Environment & Security:** Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, `SANCTUM_STATEFUL_DOMAINS`, `SESSION_SECURE_COOKIE=true`, `SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `REDIS_CLIENT=predis`, `CAMPAIGN_TIMEZONE=UTC` (or target timezone), `BREVO_WEBHOOK_SECRET`, and Stripe production keys.
3. **Separate Queue Workers (Supervisor/systemd):**
   - High-priority receipts & admin notifications: `php artisan queue:work redis --queue=default --sleep=1 --tries=3 --max-time=3600`
   - Bulk promotional campaigns: `php artisan queue:work redis --queue=campaigns --sleep=1 --max-time=3600`
4. **System Cron (`* * * * *`):**
   ```cron
   * * * * * cd /var/www/bookboost && php artisan schedule:run >> /dev/null 2>&1
   ```
5. **Brevo Webhook Endpoint:** Configure Brevo transactional webhooks to `POST https://<your-domain>/api/webhooks/brevo` with header `X-BookBoost-Brevo-Token: <BREVO_WEBHOOK_SECRET>` covering `delivered`, `opened`/`unique_opened`, `click`, `hard_bounce`, `soft_bounce`, `spam`, and `unsubscribed`.
6. **Nginx Cover Offloading (`COVER_SERVE_DRIVER=x-accel`):** Configure an `internal;` Nginx location `/_internal_covers/` mapped to `storage/app/private/covers/`.
7. **PHP-FPM & OPcache:** Enable OPcache (`opcache.enable=1`, `opcache.validate_timestamps=0` on immutable deploys) and size `pm.max_children` to available RAM.

---

## Seeded Login Details

After running `php artisan db:seed`, you can sign in immediately with:

| Role | Name | Email | Password |
| :--- | :--- | :--- | :--- |
| **Admin** | BookBoost Admin | `admin@bookboost.test` | `Admin@BookBoost123!` |
| **Author** | Elena Vance | `elena@bookboost.test` | `Author@BookBoost123!` |
| **Author** | Marcus Thorne | `marcus@bookboost.test` | `Author@BookBoost123!` |

### Stripe Test Mode Checkout
With Stripe test keys configured in `.env`, enter Stripe's test card number **`4242 4242 4242 4242`** with any future expiration date and any 3-digit CVC.
