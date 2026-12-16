# BookBoost Engineering & Design Guidelines

These guidelines define the coding, database, performance, security, UI responsiveness, and verification standards for **BookBoost**.

---

## 1. Architecture & Clean Code (Laravel 13 + Vue 3)

- **Thin Controllers:** Route HTTP validation to `FormRequest` classes, business workflows to single-purpose `Action` or `Service` classes, authorization checks to `Policy` classes, and output formatting to `JsonResource` classes.
- **Clear Naming & Bounded Complexity:** Keep functions small and readable; avoid N+1 loops, raw `env()` calls outside `config/*.php`, and duplicated logic.
- **DRY Shared Backend Workflows:** Centralize shared logic in dedicated Actions and Services:
  - Catalog & Covers: `PublicCatalogCache`, `StoreCoverImageAction`
  - Promotions & Eligibility: `PromotionEligibilityService`, `PromotionEditLock`, `CreatePromotionOrderAction`, `MarkPromotionOrderPaidAction`, `ConfirmPromotionOrderAction`, `HandleStripeWebhookAction`
  - Inquiries & Notifications: `ReplyToInquiryAction`, `SendPromotionConfirmedEmailJob`, `SendAdminCampaignSummaryNotificationJob`
  - Bulk Campaigns & BI Analytics: `DailyPromotionTemplateRenderer`, `DispatchDailyPromotionalCampaignAction`, `DispatchesCampaignBatch`, `RetryFailedCampaignDeliveriesAction`, `SendCampaignDeliveryJob`, `FinalizeDailyCampaignJob`, `CampaignAnalyticsService`, `CsvSanitizer`, `BrevoMailerService`
- **Config-Cache Cleanliness:** Keep rate limits, cover offload config, `promotions.pending_checkout_ttl_minutes`, `campaigns.*`, and `services.brevo.webhook_secret` cleanly under `config/*.php`.
- **Uniform API Envelopes & Validation Parity:** Mirror validation rules on both the Vue frontend and Laravel `FormRequest` layer, returning `{ success, data, meta, error }` via `App\Support\ApiResponse`.

---

## 2. Database, Queues & Performance Discipline

- **Non-Destructive Test Isolation:** Never use `RefreshDatabase`, `DatabaseTruncation`, or destructive migration resets. Use `Illuminate\Foundation\Testing\DatabaseTransactions` against `bookboost_test` with isolated Memurai Redis (`REDIS_DB=1`, `REDIS_CACHE_DB=2`, `REDIS_PREFIX=bookboost_test_`). Clean up temporary Redis test keys in `try ... finally`.
- **TDD & Full-Stack Verification:** Write failing tests first (`RED`), implement minimal code to pass (`GREEN`), and refine (`IMPROVE`). Cover unit invariants, feature workflows, concurrency/atomic claim locks, 5,000-subscriber stress benchmarks, open-redirect/CSV-injection/RBAC security vectors, frontend `.mjs` contracts, and live Chromium responsiveness.
- **O(1) Streaming & Bounded Aggregation:**
  - Stream large datasets using `chunkById()` + `insertOrIgnore()` (`O(1)` memory) instead of `->get()` / `->all()`.
  - Keep analytical endpoints (`CampaignAnalyticsService`) within bounded aggregate SQL queries (`<= 12` queries) and stream large downloads (`exportDeliveries`) via `streamDownload` + `chunkById(500)`.
  - Maintain composite indexes (`promotion_orders_status_dates_idx`, `promotion_orders_book_status_end_idx`, `subscribers_status_id_idx`, `campaign_deliveries_unique`, `campaign_deliveries_status_idx`, `campaign_deliveries_engagement_idx`).
- **Queue Isolation & Resilience:** Run campaign bulk delivery jobs on the `campaigns` Redis queue with `retryUntil()`, atomic `WHERE status = 'pending'` SQL claims, `Redis::throttle('brevo-campaign')`, and `failed()` orphan cleanup, keeping `default` queue responsive for checkout receipts and admin alerts.

---

## 3. Security, Webhooks & Privacy Hygiene

- **Secrets & Untracked Files:** Keep all API keys and webhook secrets strictly in `.env` (gitignored). Never track `.env`, `.env.testing`, `Project.md`, `CLAUDE.md`, `docs/`, or `.superpowers/`.
- **Strict Authorization, Ownership & Opaque Tokens:** Enforce `auth:sanctum`, `role:author` / `role:admin`, and Policies. Never make `User::$role`, `NewsletterSubscriber::$status`, `NewsletterSubscriber::$unsubscribe_token`, or `HasPublicToken::$public_token` mass-assignable, and never allow numeric IDs in URLs (`404`).
- **Open Redirect, CSV Formula & XSS Defenses:**
  - Restrict click redirects strictly to internal BookBoost allowlisted paths (`/books`, `/books/{24-char-token}`, `/contact`).
  - Sanitize CSV formula prefixes (`=`, `+`, `-`, `@`, `\t`, `\r`) via `CsvSanitizer`.
  - Escape all email template variables (`{{ ... }}`) via Blade.
- **Signed/Verified Webhooks & Bounce Protection:** Verify Stripe signatures (`StripePaymentService`) and Brevo webhook tokens (`hash_equals()` failing closed when unconfigured). Transition hard bounces/spam to `status = 'bounced'` and preserve bounced exclusion on public newsletter sign-up, while leaving valid subscribers eligible on `soft_bounce` or `401/403/404` config errors.
- **Rate Limits, Headers & Private Uploads:** Keep dual-bucket NAT-safe rate limiting (`auth`, `public-forms`, `checkout`), `SecurityHeadersMiddleware`, and `CoverController` `ETag`/`304`/`X-Content-Type-Options: nosniff` streaming active.

---

## 4. Frontend Craft & Cross-Viewport Responsiveness (Vue 3 + Tailwind CSS)

- **Composition API & Lazy Routing:** Use `<script setup>`, Pinia stores, and lazy-loaded route chunks with `router.beforeEach` role guards and `router.afterEach` campaign `bb_dt` `sessionStorage` capture.
- **Quiet Editorial Aesthetic (Zero AI Slop):** Keep `#FFFFFF` / `#F8FAFC` paper surfaces, `#0F172A` ink, `#3B499B` primary accent, `#059669`/amber/rose semantic status pills, `tabular-nums`, and `lucide-vue-next` line icons (zero purple gradients or emoji chrome).
- **Multi-Viewport Layout Rules (`375px` Mobile, `768px` Tablet, `1440px` Desktop):**
  - Keep `AppNavbar` single-line at `lg:flex` with a collapsible drawer below `lg` (`lg:hidden`).
  - Pair `hidden lg:block` (`overflow-x-auto`) desktop tables with `lg:hidden` stacked mobile/tablet cards on every list view (`AuthorBooksView`, `AuthorPromotionsView`, `AdminAuthorsView`, `AdminGenresView`, `AdminOrdersView`, `AdminSubscribersView`, `AdminCampaignsView`).
  - Wrap `Chart.js` (`vue-chartjs`) cards with `min-w-0`, pad/center empty chart boxes (`px-4 text-center`), keep wide flow pipelines inside internal `overflow-x-auto` containers (`CampaignDeliveryFlowChart.vue`), and constrain all modals with `max-h-[90vh] overflow-y-auto`.

---

## 5. Documentation & Command Verification

- **Tracked Root Markdown:** Track only `README.md`, `agents.md`, and `guidelines.md` in Git.
- **Command & Fact Accuracy:** Verify every migration, CLI command (`campaigns:send-daily`, `queue:work`, `schedule:list`), Pest/Node test count, benchmark figure, and production build command directly against the live workspace before committing or pushing.
