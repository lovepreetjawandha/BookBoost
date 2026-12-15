# BookBoost

**BookBoost** is a web application for discovering independent books and helping authors promote their releases through paid featured placements. It pairs a **Laravel 13** JSON API with a **Vue 3 + Tailwind CSS** single-page application (SPA), **Stripe** test-mode payments, and **Brevo** transactional emails.

---

## What BookBoost Does

### For Readers (Public Pages)
- **Home (`/`):** Showcases the **Featured Books** row—books that currently have an active paid promotion—and lets readers subscribe to the BookBoost newsletter.
- **Books Catalog (`/books`):** Displays all published books with live search (by title, description, or author name) and pagination. Actively promoted books always appear at the top.
- **Book Detail (`/books/:id`):** Shows a book's full description, cover image, price, author name, and whether it is currently featured.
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
- **Authors (`/admin/authors`):** View every registered author along with their published/total book count.
- **Promotion Orders (`/admin/orders`):** Monitor all promotion orders across the platform, including author, book, plan, amount, and payment status.
- **Newsletter Subscribers (`/admin/subscribers`):** View newsletter sign-ups ordered from newest to oldest.
- **Contact Inquiries & Brevo Replies (`/admin/inquiries`):** Read reader and author inquiries and send real email replies through the **Brevo** transactional email API. Each reply is recorded in `admin_action_logs`, and an already-replied inquiry cannot be replied to twice.

---

## How the Project Works Under the Hood

BookBoost separates responsibilities cleanly between a backend API and a frontend SPA inside one repository:

1. **Laravel 13 Backend (`app/`, `routes/api.php`):**
   - Exposes REST endpoints under `/api/public/*`, `/api/auth/*`, `/api/author/*`, `/api/admin/*`, and `/api/webhooks/stripe`.
   - Uses a clean, layered request flow: `Controller -> FormRequest -> Action / Service -> Policy -> Model -> JsonResource`.
   - Secures accounts with **Laravel Sanctum** tokens, role middleware (`role:author`, `role:admin`), ownership policies (`BookPolicy`, `PromotionOrderPolicy`), rate limiters (`auth`, `public-forms`, `checkout`), and defensive security headers (`SecurityHeadersMiddleware`).
2. **Vue 3 + Tailwind CSS Frontend (`resources/js/`):**
   - Laravel serves `resources/views/app.blade.php`, which boots the Vue 3 (`<script setup>`) SPA.
   - **Pinia** stores (`auth`, `books`, `promotions`, `admin`, `toast`) manage client state, while **Vue Router** enforces role-based navigation guards before entering Author or Admin routes.
3. **How Promoted Books Automatically Become Featured:**
   - When an author starts checkout (`CreatePromotionOrderAction`), the server looks up the plan's price and duration directly from `promotion_plans`, sets `promotion_ends_at = promotion_date + duration_days`, creates a `pending` order, and initializes a Stripe `PaymentIntent`.
   - Once Stripe confirms payment—either via the frontend confirmation endpoint (`ConfirmPromotionOrderAction`) or via the signed Stripe webhook (`HandleStripeWebhookAction`)—the order is marked `paid` inside a locked database transaction.
   - Whenever visitors load the Home page or Books catalog (`PublicBookController`), BookBoost checks for `paid` orders where `promotion_date <= today < promotion_ends_at`. Promoted books automatically rise to the Featured row and the top of the catalog during their booked dates, and automatically step back when their window ends.

---

## Why and How BookBoost Is Heavily Optimized

BookBoost is built to stay fast and responsive as the catalog grows:

1. **Precomputed `promotion_ends_at` + Composite Database Indexes:**
   Instead of computing end dates on the fly during catalog reads, `promotion_orders` stores `promotion_ends_at` up front and indexes `(status, promotion_date, promotion_ends_at)` (`promotion_orders_status_dates_idx`) as well as `(book_id, status, promotion_ends_at)` (`promotion_orders_book_status_end_idx`). Checking which books are actively featured is an instant index lookup.
2. **N+1-Free Eager Loading (`with()` & `withCount()`):**
   Public catalog, author dashboard, and admin list endpoints eagerly load related models (`author`, `activePromotionOrder.plan`, `user`, `book`, `plan`, `repliedBy`) and aggregate counts (`withCount('books')`), keeping database query counts flat per page.
3. **Smart Short-TTL Catalog Caching (`PublicCatalogCache`):**
   Public featured and paginated catalog responses are cached for 5 minutes (300 seconds) under a monotonic version key (`catalog_cache_version`) and date scope. Whenever a book is created, updated, or deleted—or a promotion order becomes `paid`—`PublicCatalogCache::forgetCatalog()` bumps the version so readers immediately see updated listings without stale cache artifacts.
4. **Private Local Cover Storage Streamed Safely:**
   Uploaded book covers (JPEG, PNG, WebP up to 2 MB) are stored outside `public/` on Laravel's private `local` disk (`storage/app/private/covers/`) and streamed through `GET /api/public/covers/{book}` (`CoverController`). The controller enforces draft-visibility rules, path-traversal checks, `X-Content-Type-Options: nosniff`, and cache headers (`public, max-age=3600` for published covers).
5. **Lazy-Loaded Vue Router Chunks & Debounced Search:**
   Every route in `resources/js/router/index.js` uses dynamic `import(...)` code splitting, so public readers do not download Author or Admin dashboard bundles. On `/books`, search input is debounced by 300 ms to avoid firing API calls on every keystroke, and paginated endpoints cap `per_page` between `1` and `50`.

---

## Local Setup Instructions

### Prerequisites
- **PHP 8.3+** (built and verified with PHP 8.3.14) with `gd`, `mbstring`, `openssl`, `pdo_mysql`, and `fileinfo` extensions
- **Composer**
- **Node.js 18+ and npm**
- **MariaDB or MySQL**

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

Update `.env` with your local database, Stripe test-mode credentials, and Brevo credentials:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=bookboost
DB_USERNAME=root
DB_PASSWORD=

MAIL_FROM_ADDRESS="your-verified-sender@example.com"
MAIL_FROM_NAME="BookBoost"
BREVO_API_KEY=<your-brevo-api-key>

STRIPE_KEY=<your-stripe-publishable-key>
STRIPE_SECRET=<your-stripe-secret-key>
STRIPE_WEBHOOK_SECRET=<your-stripe-webhook-secret>
```
Make sure `MAIL_FROM_ADDRESS` is a verified sender in your Brevo account so inquiry replies deliver cleanly.

Create `.env.testing` pointing to `bookboost_test` (with `APP_ENV=testing` and `DB_DATABASE=bookboost_test`) before running the test suite.

### 4. Run Migrations and Seed Sample Data
```bash
php artisan migrate
php artisan db:seed
```
`DatabaseSeeder` is idempotent and seeds the admin account, two sample authors, the four promotion plans, six sample published books with generated cover PNGs, and two active featured promotions.

### 5. Build Frontend Assets and Start the Server
```bash
npm run build
php artisan serve
```
*(On Windows PowerShell, use `npm.cmd run build`. For live frontend hot reload during development, run `npm run dev` in a second terminal.)*

Visit `http://127.0.0.1:8000` in your browser.

### 6. Run the Test Suite
```bash
php artisan test
```
Tests run against `bookboost_test` using `DatabaseTransactions` so your seeded `bookboost` database stays untouched and tests remain non-destructive.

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
