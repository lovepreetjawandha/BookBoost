# BookBoost Agent Instructions

This file defines the mandatory operational, architectural, testing, and security rules for any engineer or AI agent working in the **BookBoost** repository.

---

## 1. Runtime & Environment (Windows Local Workspace)

- **PHP CLI:** Invoke `D:\wamp64\bin\php\php8.3.14\php.exe` for all `artisan`, `composer`, `pint`, and Pest/PHPUnit commands. Ensure `php.ini` configures a valid CA bundle (`curl.cainfo` / `openssl.cafile`) for outbound Stripe/Brevo HTTPS calls.
- **Composer:** Invoke `D:\wamp64\bin\php\php8.3.14\php.exe D:\pixelforge\composer.phar ...`.
- **Node / Vite:** Invoke `npm.cmd` (for example `npm.cmd run build`) rather than `npm.ps1` in PowerShell, and `node --test tests/Unit/Frontend/*.test.mjs` for JS unit checks.
- **Databases & Redis:**
  - Development database: `bookboost` (configured in `.env`, MariaDB port `3307`), with live Memurai Redis on `127.0.0.1:6379` (`REDIS_CLIENT=predis`, `REDIS_DB=0`, `REDIS_CACHE_DB=1`).
  - Isolated test database: `bookboost_test` (configured in `.env.testing` and `phpunit.xml`, MariaDB port `3307`), with isolated Redis DBs (`REDIS_DB=1`, `REDIS_CACHE_DB=2`, `REDIS_PREFIX=bookboost_test_`) so `Cache::flush()` and Redis queue tests never clear dev sessions or cache.
- **Vite Dev vs Production Manifest Testing:** Stop `npm.cmd run dev` (removing `public/hot`) and ensure `npm.cmd run build` is current before running `SecurityHeadersAndRoleMiddlewareTest`.

---

## 2. Non-Negotiable Database & Testing Rules

- **NEVER** use Laravel's `RefreshDatabase` or `DatabaseTruncation` traits in tests.
- **NEVER** run destructive migration commands (`migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`) without explicit user permission. Only run forward migrations (`artisan migrate --force` and `artisan migrate --env=testing --force`).
- Always use `Illuminate\Foundation\Testing\DatabaseTransactions` (bound in `tests/Pest.php` for `Feature`, `Unit/Models`, `Unit/Services`) against `bookboost_test` so consecutive test runs stay repeatable and leave zero dirty rows. Real Redis DB 1 test keys (`queues:campaigns*`, limiters) MUST be cleaned up in `try ... finally`.
- Follow **TDD (`RED -> GREEN -> IMPROVE`)** for every behavior change or bug fix.
- Verify `vendor/bin/pint --test`, the full Pest suite (`php artisan test`), `node --test tests/Unit/Frontend/*.test.mjs`, and `npm.cmd run build` pass cleanly after changes.

---

## 3. Architecture & Dynamic Domain Rules

- **Everything Dynamic Where Possible:** Genres, promotion plans (`Pillowtalkbooks`, `13 Horror Street`, `Momma Says Read`, `Perma Free`), genre/weekday/free-book/30-day cooldown eligibility (`PromotionEligibilityService`), featured book ranking, campaign metrics (`CampaignAnalyticsService`), and notifications must be driven from the database—never hardcode plans, genre IDs, featured book IDs, or static dashboard lists.
- **Backend Layering:** Keep controllers thin:
  `Controller -> FormRequest -> Action / Service -> Policy -> Model -> JsonResource`
- **Consistent API Envelope:** Return structured JSON envelopes via `App\Support\ApiResponse` (`success`, `data`, `meta`, `error`).
- **Atomic Multi-Step Writes:** Wrap order creation, superseded pending-checkout cancellation (`pending_checkout_ttl_minutes`), payment confirmation, Stripe webhook reconciliation, inquiry replies, Brevo campaign webhook updates, campaign finalization (`FinalizeDailyCampaignJob`), failed-delivery retries (`RetryFailedCampaignDeliveriesAction`), and unsubscribe transitions in `DB::transaction(...)` with `lockForUpdate()`.
- **Promotion Anti-Bypass Invariants (Task 1):**
  - Books require an active `Genre` (`genre_id`) and allow `$0.00` pricing.
  - Author book edits enforce `PromotionEditLock` while a `paid` or non-expired `pending` promotion exists (blocking genre shifts away from plan requirements, raising price `> $0.00` during *Perma Free*, or unpublishing to `draft`).
  - Both frontend `@vuepic/vue-datepicker` AND backend `PromotionEligibilityService` enforce `allowed_weekdays`, `all_genres`/genre allowlist, `requires_free_book`, and inclusive 30-day per-book cooldown measured from promotion `start_date`.
- **Daily Email Campaign & Redis Queue Invariants (Task 2):**
  - Keep bulk campaign dispatch (`SendCampaignDeliveryJob`, `FinalizeDailyCampaignJob`) strictly on the dedicated `campaigns` queue (`config('bookboost.campaigns.queue')`), separate from `default` transactional receipts (`SendPromotionConfirmedEmailJob`, `SendAdminCampaignSummaryNotificationJob`).
  - Stream eligible `NewsletterSubscriber::subscribed()` rows via `chunkById()`, insert `daily_campaign_deliveries` via `insertOrIgnore` (`UNIQUE(campaign_id, subscriber_id)`), pre-render static HTML/text templates **once** per campaign (`DailyPromotionTemplateRenderer`), and claim jobs atomically (`WHERE status = 'pending'`) before sending.
  - Preserve `retryUntil()` + DB-backed `$delivery->attempts` tracking alongside `Redis::throttle('brevo-campaign')` and implement `failed()` cleanup so throttled or exhausted jobs never leave `daily_campaign_deliveries` stuck in `'pending'` or `'processing'`.
  - Distinguish Brevo errors cleanly: `BrevoTransientException` (`429`/`5xx`/`ConnectionException`) -> backoff retry, `BrevoRecipientBounceException` (`400`) -> fail + blacklist subscriber `bounced`, `BrevoPermanentException` (`401`/`403`/`404`) -> fail without blacklisting valid subscribers. Keep `unique_daily_key` (`daily:YYYY-MM-DD`) strictly on `'daily'` runs and `NULL` on `'test'` batches.
- **Dynamic Configuration & Cache Compatibility:** Never call `env()` outside `config/*.php`. All rate limits, cover offload settings, `promotions.pending_checkout_ttl_minutes`, `campaigns.*`, and `services.brevo.webhook_secret` live in `config/*.php` so `artisan config:cache` works cleanly.
- **Query Performance & Caching:** Prevent N+1 queries with explicit eager loading (`with(...)`, `withCount(...)`) and bounded SQL aggregation (`CampaignAnalyticsService`), stream large CSV exports via `chunkById(500)`, maintain composite indexes on hot filter/sort paths, invalidate `PublicCatalogCache::forgetCatalog()` when books or paid promotions change, and serve published covers with `ETag`/`304` + `COVER_SERVE_DRIVER`.

---

## 4. Security & Secrets Invariants

- **Secrets Stay in `.env`:** Never hardcode `BREVO_API_KEY`, `BREVO_WEBHOOK_SECRET`, `STRIPE_KEY`, `STRIPE_SECRET`, or `STRIPE_WEBHOOK_SECRET` in source files, tests, or documentation.
- **Role, Auth & Ownership Enforcement:**
  - Keep `role` out of `User::$fillable`; public registration must always force `role = 'author'`.
  - Keep `unsubscribe_token`, `status`, `unsubscribed_at`, and `bounced_at` out of `NewsletterSubscriber::$fillable`; preserve `bounced` exclusion when public emails re-subscribe.
  - Browser SPA authentication uses HTTP-only `SameSite=lax` Sanctum session cookies + `/sanctum/csrf-cookie`; stateless API clients use `SANCTUM_EXPIRATION=1440` expiring Bearer tokens.
  - Protect every Author and Admin route with `auth:sanctum` and `role:author` / `role:admin` middleware, enforce record ownership with Policies (`$this->authorize(...)`), keep NAT-safe dual-bucket rate limiters active, and keep `public_token` (`HasPublicToken`) as the strict route key on `Book`, `PromotionOrder`, `ContactInquiry`, `DailyCampaign`, `DailyCampaignDelivery`, and `AdminNotification` (never expose numeric IDs in URLs).
- **Tracking, Exports & Webhooks:**
  - Validate click tracking `?target=` strictly against the internal path allowlist (`/books`, `/books/{24-char-token}`, `/contact`) to prevent open redirects.
  - Neutralize CSV formula cells starting with `=`, `+`, `-`, `@`, `\t`, or `\r` (even after leading control/whitespace) via `CsvSanitizer`.
  - Verify Stripe webhook signatures via `StripePaymentService::constructWebhookEvent()` and Brevo webhooks via constant-time `hash_equals()` on `services.brevo.webhook_secret` (failing closed when unset).
  - Store uploaded cover images on the private `local` disk (`covers/`), validate MIME types (`jpeg`, `png`, `webp`) and size (`<= 2MB`), and stream through `CoverController` with path-traversal checks and `X-Content-Type-Options: nosniff`.
  - Send Brevo inquiry replies before mutating inquiry status (`502` on failure, `409 Conflict` on duplicate reply), and audit admin actions (inquiry replies, test campaign dispatches, failed delivery retries) in `admin_action_logs`.

---

## 5. Git & Documentation Hygiene

- Among Markdown files, track **only** `README.md`, `agents.md`, and `guidelines.md` in Git.
- Keep `.env`, `.env.testing`, `Project.md`, `CLAUDE.md`, `docs/`, `.worktrees/`, and `.superpowers/` untracked and gitignored.
- Keep `README.md` accurate, factual, and written in clear human language with up-to-date setup, queue/scheduler, benchmark, and test commands.
