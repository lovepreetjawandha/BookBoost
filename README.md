# BookBoost

**BookBoost** is a web application for discovering independent books and helping authors promote their releases through paid featured placements. It pairs a **Laravel 13** JSON API with a **Vue 3 + Tailwind CSS** single-page application (SPA), **Stripe** test-mode payments, and **Brevo** transactional emails.

---

## What BookBoost Does

### For Readers (Public Pages)
- **Home (`/`):** Showcases the **Featured Books** row—books that currently have an active paid promotion—and lets readers subscribe to the BookBoost newsletter.
- **Books Catalog (`/books`):** Displays all published books with live search (by title, description, or author name) and pagination. Actively promoted books always appear at the top.
- **Book Detail (`/books/:publicToken`):** Shows a book's full description, cover image, price, author name, and whether it is currently featured using an opaque 24-character `public_token` instead of sequential database IDs.
- **Contact (`/contact`):** Lets anyone send a message or question to the BookBoost team.

### For Authors (Author Dashboard)
- **Register & Log In (`/register`, `/login`):** Authors can create an account or sign in securely. Public registration always assigns the `author` role.
- **Manage Books (`/author/books`):** Authors can add new books, upload or replace cover images, set prices, save works as `draft`, or publish them (`published`). Each author can only view, edit, or delete their own books.
- **Choose a Promotion Plan (`/author/promote`):** Authors can pick one of four database-driven promotion plans for any of their published books, choose a start date, and pay via **Stripe** test-mode checkout:
  1. **Daily Feature Boost** — `$19.00` for `1` day
  2. **Weekend Spotlight** — `$49.00` for `3` days
  3. **Newsletter Takeover** — `$99.00` for `7` days
  4. **Full Launch Stack** — `$199.00` for `14` days
- **Track Promotions (`/author/promotions`):** Authors can view their order history, payment status (`pending`, `paid`, `failed`), and promotion date windows.

### For Admins (Admin Dashboard)
- **Overview (`/admin`):** Quick operational summary across authors, orders, inquiries, and subscribers.
- **Authors (`/admin/authors`):** View every registered author along with their total book count.
- **Promotion Orders (`/admin/orders`):** Monitor all promotion orders across the platform, including author, book, plan, amount, and payment status.
- **Newsletter Subscribers (`/admin/subscribers`):** View newsletter sign-ups ordered from newest to oldest.
- **Contact Inquiries & Brevo Replies (`/admin/inquiries`):** Read reader and author inquiries and send real email replies through the **Brevo** transactional email API. Each reply is recorded in `admin_action_logs`, and an already-replied inquiry cannot be replied to twice.

---

## How the Project Works Under the Hood

BookBoost separates responsibilities cleanly between a backend API and a frontend SPA inside one repository:

1. **Laravel 13 Backend (`app/`, `routes/api.php`):**
   - Exposes REST endpoints under `/api/public/*`, `/api/auth/*`, `/api/author/*`, `/api/admin/*`, and `/api/webhooks/stripe`.
   - Uses a clean, layered request flow: `Controller -> FormRequest -> Action / Service -> Policy -> Model -> JsonResource`.
   - Secures accounts with dual-mode **Laravel Sanctum** auth (HTTP-only `SameSite=lax` session cookies + CSRF protection for the browser SPA, and expiring `1440`-minute Bearer tokens for stateless API clients), role middleware (`role:author`, `role:admin`), ownership policies (`BookPolicy`, `PromotionOrderPolicy`), opaque 24-character `public_token` route keys (`HasPublicToken`) across books, promotion orders, and contact inquiries (blocking numeric ID enumeration with `404`), NAT-safe rate limiters (`auth`, `public-forms`, `checkout`), and defensive security headers (`SecurityHeadersMiddleware`).
2. **Vue 3 + Tailwind CSS Frontend (`resources/js/`):**
   - Laravel serves `resources/views/app.blade.php`, which boots the Vue 3 (`<script setup>`) SPA.
   - **Pinia** stores (`auth`, `books`, `promotions`, `admin`, `toast`) manage client state, while **Vue Router** enforces role-based navigation guards before entering Author or Admin routes.
3. **How Promoted Books Automatically Become Featured:**
   - When an author starts checkout (`CreatePromotionOrderAction`), the server looks up the plan's price and duration directly from `promotion_plans`, sets `promotion_ends_at = promotion_date + duration_days`, creates a `pending` order, and initializes a Stripe `PaymentIntent`.
   - Once Stripe confirms payment—either via the frontend confirmation endpoint (`ConfirmPromotionOrderAction`) or via the signed Stripe webhook (`HandleStripeWebhookAction`)—`MarkPromotionOrderPaidAction` marks the order `paid` inside a locked database transaction, clears the public catalog cache, and queues a confirmation receipt email (`SendPromotionConfirmedEmailJob`) via Brevo after the transaction commits. Admin contact inquiry replies stay synchronous so any Brevo failure immediately surfaces to the admin without falsely marking an inquiry as replied.
   - Whenever visitors load the Home page or Books catalog (`PublicBookController`), BookBoost checks for `paid` orders where `promotion_date <= today < promotion_ends_at`. Promoted books automatically rise to the Featured row and the top of the catalog during their booked dates, and automatically step back when their window ends.

---

## Why and How BookBoost Is Heavily Optimized

BookBoost is built to stay fast and responsive as the catalog grows:

1. **Precomputed `promotion_ends_at` + Composite Database Indexes:**
   Instead of computing end dates on the fly during catalog reads, `promotion_orders` stores `promotion_ends_at` up front and indexes `(status, promotion_date, promotion_ends_at)` (`promotion_orders_status_dates_idx`) as well as `(book_id, status, promotion_ends_at)` (`promotion_orders_book_status_end_idx`). Checking which books are actively featured is an instant index lookup.
2. **N+1-Free Eager Loading (`with()` & `withCount()`):**
   Public catalog, author dashboard, and admin list endpoints eagerly load related models (`author`, `activePromotionOrder.plan`, `user`, `book`, `plan`, `repliedBy`) and aggregate counts (`withCount('books')`), keeping database query counts flat per page.
3. **Live Redis Caching, Sessions & Rate Limiting (`Memurai` / `Redis` + `predis/predis`):**
   Instead of hitting MariaDB on every page load for sessions, rate-limit counters, and cached catalog listings, BookBoost stores sessions, cache entries, queues, and rate-limiter buckets in **Redis** (`127.0.0.1:6379`). Public featured and paginated catalog responses are cached for 5 minutes (300 seconds) under a monotonic version key (`catalog_cache_version`) and date scope. Whenever a book is created, updated, or deleted—or a promotion order becomes `paid`—`PublicCatalogCache::forgetCatalog()` bumps the version so readers immediately see updated listings without stale cache artifacts.
4. **Private Cover Storage with `ETag` / `304` Caching & Web-Server Offloading:**
   Uploaded book covers (JPEG, PNG, WebP up to 2 MB) are stored outside `public/` on Laravel's private `local` disk (`storage/app/private/covers/`) and served through `GET /api/public/covers/{public_token}` (`CoverController`). The controller enforces draft-visibility rules, path-traversal checks, and `X-Content-Type-Options: nosniff`. Published covers include strong `ETag`, `Last-Modified`, and `Cache-Control: public, max-age=86400` headers and answer repeat browser requests with an empty `304 Not Modified`. In production, `COVER_SERVE_DRIVER` can switch from PHP streaming (`php`) to `x-accel` (`X-Accel-Redirect` for Nginx) or `x-sendfile` (`X-Sendfile` for Apache) so PHP validates permissions and the web server streams the file directly.
5. **NAT-Safe Rate Limiting & Background Order Receipt Emails:**
   Login, registration, newsletter, and contact endpoints use dual-bucket rate limits in `config/bookboost.php` (`20/min` per `email + IP` for auth, `15/min` per `email + IP` for public forms, plus a `60/min` per-IP ceiling). That keeps separate users behind the same office or campus NAT from locking each other out while still stopping single-IP spam or credential-stuffing floods. Post-checkout promotion receipt emails run asynchronously on the Redis queue (`SendPromotionConfirmedEmailJob`) with automatic retries (`3` tries, `10s`/`60s` backoff) so checkout confirmation returns immediately.
6. **Lazy-Loaded Vue Router Chunks, Cookie Auth & Debounced Search:**
   Every route in `resources/js/router/index.js` uses dynamic `import(...)` code splitting, so public readers do not download Author or Admin dashboard bundles. Browser logins store zero tokens in `localStorage`—sessions live in HTTP-only cookies—and `/books` debounces live search input by 300 ms while capping `per_page` between `1` and `50`.

---

## Local Setup Instructions

### Prerequisites
- **PHP 8.3+** (built and verified with PHP 8.3.14) with `gd`, `mbstring`, `openssl`, `pdo_mysql`, and `fileinfo` extensions
- **Composer**
- **Node.js 18+ and npm**
- **MariaDB or MySQL**
- **Redis** (on Windows, **Memurai Developer 4.1.2+** running on `127.0.0.1:6379`; BookBoost uses `predis/predis`, so no custom PHP Redis DLL is required)

### 1. Install Backend and Frontend Dependencies
```bash
composer install
npm install
```
*(On Windows PowerShell, run `npm.cmd install` if script execution policy blocks `npm.ps1`.)*

### 2. Create Databases
Create two MariaDB/MySQL databases so automated tests never touch your development data:
```sql
CREATE DATABASE bookboost CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE bookboost_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### 3. Configure `.env` and `.env.testing`
Copy `.env.example` to `.env` and generate the application key:
```bash
cp .env.example .env
php artisan key:generate
```

Update `.env` with your local database, Redis, cover serving, rate-limit, Stripe test-mode, and Brevo credentials:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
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

RATE_LIMIT_AUTH=20
RATE_LIMIT_AUTH_IP=60
RATE_LIMIT_PUBLIC_FORMS=15
RATE_LIMIT_PUBLIC_FORMS_IP=60
RATE_LIMIT_CHECKOUT=15

MAIL_FROM_ADDRESS="your-verified-sender@example.com"
MAIL_FROM_NAME="BookBoost"
BREVO_API_KEY=<your-brevo-api-key>

STRIPE_KEY=<your-stripe-publishable-key>
STRIPE_SECRET=<your-stripe-secret-key>
STRIPE_WEBHOOK_SECRET=<your-stripe-webhook-secret>
```
Make sure `MAIL_FROM_ADDRESS` is a verified sender in your Brevo account so inquiry replies and promotion receipts deliver cleanly.

Create `.env.testing` pointing to `bookboost_test` (with `APP_ENV=testing`, `DB_DATABASE=bookboost_test`, `QUEUE_CONNECTION=sync`, `REDIS_DB=1`, `REDIS_CACHE_DB=2`, and `REDIS_PREFIX=bookboost_test_`) so automated tests exercise live Redis without touching your local dev session or cache keys.

### 4. Run Migrations and Seed Sample Data
```bash
php artisan migrate
php artisan db:seed
```
`DatabaseSeeder` is idempotent and seeds the admin account, two sample authors, the four promotion plans, six sample published books with generated cover PNGs, and two active featured promotions.

### 5. Build Frontend Assets, Start the Server & Queue Worker
```bash
npm run build
php artisan serve
php artisan queue:work redis --tries=3
```
*(On Windows PowerShell, use `npm.cmd run build`. Run `php artisan queue:work redis --tries=3` in a separate terminal when testing queued promotion receipt emails locally, and `npm run dev` for live frontend hot reload.)*

Visit `http://127.0.0.1:8000` in your browser.

### 6. Run the Test Suite
```bash
php artisan test
```
Tests run against `bookboost_test` using `DatabaseTransactions` and isolated Redis DBs (`REDIS_DB=1`, `REDIS_CACHE_DB=2`) so your seeded `bookboost` database and local dev sessions stay untouched.

---

## Production Deployment Checklist (Nginx + PHP-FPM + Redis)

1. **Application Caches & Build:**
   ```bash
   npm run build
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
2. **Environment & Sanctum:** Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, `SANCTUM_STATEFUL_DOMAINS`, `SESSION_SECURE_COOKIE=true` (behind HTTPS), `CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`, and `REDIS_CLIENT=predis`.
3. **Background Queue Worker:** Keep `php artisan queue:work redis --sleep=3 --tries=3 --max-time=3600` running under Supervisor/systemd so `SendPromotionConfirmedEmailJob` delivers Brevo promotion receipts reliably.
4. **Nginx Cover Offloading (`COVER_SERVE_DRIVER=x-accel`):** Point an `internal;` Nginx location `/_internal_covers/` at `storage/app/private/covers/` so PHP validates draft permissions and Nginx serves cover bytes directly.
5. **PHP-FPM & OPcache:** Enable OPcache (`opcache.enable=1`, `opcache.validate_timestamps=0` on immutable deploys) and size PHP-FPM `pm.max_children` to fit available RAM.

---

## Seeded Login Details

After running `php artisan db:seed`, you can sign in immediately with these accounts:

| Role | Name | Email | Password |
| :--- | :--- | :--- | :--- |
| **Admin** | BookBoost Admin | `admin@bookboost.test` | `Admin@BookBoost123!` |
| **Author** | Elena Vance | `elena@bookboost.test` | `Author@BookBoost123!` |
| **Author** | Marcus Thorne | `marcus@bookboost.test` | `Author@BookBoost123!` |

### Stripe Test Mode Checkout
When promoting a book as an author with your Stripe test keys configured, enter Stripe's test card number **`4242 4242 4242 4242`** along with any future expiration date and any 3-digit CVC.
