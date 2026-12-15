# BookBoost Agent Instructions

This file defines the mandatory operational, architectural, testing, and security rules for any engineer or AI agent working in the **BookBoost** repository.

---

## 1. Runtime & Environment (Windows Local Workspace)

- **PHP CLI:** Invoke `D:\wamp64\bin\php\php8.3.14\php.exe` for all `artisan`, `composer`, and Pest/PHPUnit commands.
- **Composer:** Invoke `D:\wamp64\bin\php\php8.3.14\php.exe D:\pixelforge\composer.phar ...`.
- **Node / Vite:** Invoke `npm.cmd` (for example `npm.cmd run build`) rather than `npm.ps1` in PowerShell.
- **Databases & Redis:**
  - Development database: `bookboost` (configured in `.env`), with live Memurai Redis on `127.0.0.1:6379` (`REDIS_CLIENT=predis`, `REDIS_DB=0`, `REDIS_CACHE_DB=1`).
  - Isolated test database: `bookboost_test` (configured in `.env.testing` and `phpunit.xml`), with isolated Redis DBs (`REDIS_DB=1`, `REDIS_CACHE_DB=2`, `REDIS_PREFIX=bookboost_test_`) so `Cache::flush()` never clears dev sessions or cache.

---

## 2. Non-Negotiable Database & Testing Rules

- **NEVER** use Laravel's `RefreshDatabase` or `DatabaseTruncation` traits in tests.
- **NEVER** run destructive migration commands (`migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`) without explicit user permission.
- Always use `Illuminate\Foundation\Testing\DatabaseTransactions` (or explicit non-destructive cleanup) against `bookboost_test` so consecutive test runs stay repeatable and leave zero dirty rows.
- Follow **TDD (`RED -> GREEN -> IMPROVE`)** for every behavior change or bug fix.
- Verify the full Pest suite (`php artisan test`) passes cleanly after changes.

---

## 3. Architecture & Dynamic Domain Rules

- **Everything Dynamic Where Possible:** Promotion plans, featured book eligibility, catalog ranking, dashboard counts, and inquiry statuses must be driven from the database—never hardcode plans, featured book IDs, or static dashboard lists.
- **Backend Layering:** Keep controllers thin:
  `Controller -> FormRequest -> Action / Service -> Policy -> Model -> JsonResource`
- **Consistent API Envelope:** Return structured JSON envelopes via `App\Support\ApiResponse` (`success`, `data`, `meta`, `error`).
- **Atomic Multi-Step Writes:** Wrap order creation, payment confirmation, Stripe webhook reconciliation, and inquiry replies in `DB::transaction(...)` with `lockForUpdate()` where concurrent updates can race.
- **Dynamic Configuration & Cache Compatibility:** Never call `env()` outside `config/*.php`. All tunable rate limits (`auth`, `auth_ip`, `public_forms`, `public_forms_ip`, `checkout`) and cover offload settings (`driver`, `x_accel_prefix`, `public_max_age`) live in `config/bookboost.php` so `artisan config:cache` works cleanly.
- **Query Performance & Cover Delivery:** Prevent N+1 queries with explicit eager loading (`with(...)`, `withCount(...)`) and maintain composite indexes on hot filter/sort paths. Published covers use strong `ETag`/`304 Not Modified` caching and support `COVER_SERVE_DRIVER` (`php` | `x-accel` | `x-sendfile`) without altering draft access controls.
- **Cache Invalidation & Queued Receipts:** Whenever books or paid promotions change, call `PublicCatalogCache::forgetCatalog()` so cached public pages reflect updates immediately. Centralize `pending -> paid` transitions in `MarkPromotionOrderPaidAction` and dispatch `SendPromotionConfirmedEmailJob` with `->afterCommit()`.

---

## 4. Security & Secrets Invariants

- **Secrets Stay in `.env`:** Never hardcode `BREVO_API_KEY`, `STRIPE_KEY`, `STRIPE_SECRET`, or `STRIPE_WEBHOOK_SECRET` in source files, tests, or documentation.
- **Role, Auth & Ownership Enforcement:**
  - Keep `role` out of `User::$fillable`; public registration must always force `role = 'author'`.
  - Browser SPA authentication uses HTTP-only `SameSite=lax` Sanctum session cookies + `/sanctum/csrf-cookie` (`bootstrap/app.php` `statefulApi()`, zero `localStorage` tokens); stateless API clients use `SANCTUM_EXPIRATION=1440` expiring Bearer tokens.
  - Protect every Author and Admin route with `auth:sanctum` and `role:author` / `role:admin` middleware, enforce record ownership with Policies (`$this->authorize(...)`) to prevent IDOR, keep NAT-safe dual-bucket rate limiters (`email + IP` + per-IP ceiling) active, and keep `public_token` (`HasPublicToken`) as the strict route key on `Book`, `PromotionOrder`, and `ContactInquiry` (out of `$fillable`, with `book_token` on checkout) so numeric IDs in URLs always return `404`.
- **Uploads & Streaming:** Store uploaded cover images on the private `local` disk (`covers/`), validate MIME types (`jpeg`, `png`, `webp`) and size (`<= 2MB`), and stream them through `CoverController` with path-traversal checks and `X-Content-Type-Options: nosniff`.
- **External Integrations:**
  - Verify Stripe webhook signatures via `StripePaymentService::constructWebhookEvent()`.
  - Send Brevo inquiry replies before mutating inquiry status; if Brevo fails, leave the inquiry `pending` and return `502`. Reject duplicate replies with `409 Conflict`.
  - Record admin inquiry replies in `admin_action_logs`.

---

## 5. Git & Documentation Hygiene

- Among Markdown files, track **only** `README.md`, `agents.md`, and `guidelines.md` in Git.
- Keep `.env`, `.env.testing`, `Project.md`, `CLAUDE.md`, `docs/`, and `.superpowers/` untracked and gitignored.
- Keep `README.md` written in clear, everyday human language explaining how BookBoost works and why its optimizations matter.
