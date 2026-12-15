# BookBoost Engineering & Design Guidelines

These guidelines define the coding, database, testing, security, UI, and documentation standards for **BookBoost**.

---

## 1. Architecture & Clean Code (Laravel 13 + Vue 3)

- **Thin Controllers:** Route HTTP validation to `FormRequest` classes, business workflows to single-purpose `Action` or `Service` classes, authorization checks to `Policy` classes, and output formatting to `JsonResource` classes.
- **Clear Naming:** Use descriptive, self-documenting names for variables, methods, Actions, Pinia stores, and Vue components. Avoid cryptic abbreviations and magic numbers.
- **DRY Shared Logic:** Centralize repeated backend rules in Actions/Services (`PublicCatalogCache`, `StoreCoverImageAction`, `CreatePromotionOrderAction`, `MarkPromotionOrderPaidAction`, `ConfirmPromotionOrderAction`, `HandleStripeWebhookAction`, `ReplyToInquiryAction`, `SendPromotionConfirmedEmailJob`) and shared frontend logic in Pinia stores, `useValidation`, and reusable UI components.
- **Config-Cache Cleanliness:** Keep all tunable rate limits and cover offload settings in `config/bookboost.php` and never call `env()` outside `config/*.php`.
- **Validation Parity & API Envelopes:** Mirror validation rules clearly on both the Vue frontend and Laravel `FormRequest` layer, returning uniform `{ success, data, meta, error }` JSON responses via `App\Support\ApiResponse`.
- **Dynamic Database-Driven Features:** Keep promotion plans, featured status (`promotion_date <= today < promotion_ends_at`), search, pagination, and dashboard summaries fully database-driven.

---

## 2. Database & Testing Discipline

- **No Destructive Test/Migration Helpers:**
  - Never use `RefreshDatabase` or `DatabaseTruncation` in PHPUnit/Pest tests.
  - Never run `migrate:refresh`, `migrate:reset`, or `migrate:rollback` without explicit user permission.
- **Non-Destructive Test Isolation:** Run all Pest tests against `bookboost_test` using `DatabaseTransactions` and isolated Redis DBs (`REDIS_DB=1`, `REDIS_CACHE_DB=2`, `REDIS_PREFIX=bookboost_test_`) so tests stay fast, repeatable, and harmless to seeded development data and dev Redis sessions.
- **TDD Workflow:** Write failing tests first (`RED`), implement minimal code to pass (`GREEN`), and refine (`IMPROVE`). Cover unit rules, feature flows, edge cases, role/IDOR access control, rate limiting, and Stripe webhook signature verification.
- **Query & Transaction Discipline:**
  - Use explicit eager loading (`with(...)` and `withCount(...)`) to eliminate N+1 queries.
  - Keep composite indexes aligned with real query filters (`promotion_orders_status_dates_idx`, `promotion_orders_book_status_end_idx`).
  - Wrap multi-step state changes in `DB::transaction(...)` with `lockForUpdate()` for concurrent safety.

---

## 3. Security & Secrets Hygiene

- **Environment Secrets Only:** Store `BREVO_API_KEY`, `STRIPE_KEY`, `STRIPE_SECRET`, and `STRIPE_WEBHOOK_SECRET` strictly in `.env` (gitignored). Never commit `.env`, `.env.testing`, `Project.md`, or `docs/` to Git.
- **Authorization & Anti-IDOR:** Enforce `$this->authorize(...)` via Policies and `EnsureUserHasRole` middleware on every protected endpoint. Never allow mass assignment of `User::$role` or `HasPublicToken::$public_token`, keep strict `public_token` route binding on `Book`, `PromotionOrder`, and `ContactInquiry`, and use `book_token` on checkout so no URL exposes sequential numeric IDs.
- **Dual-Mode Auth & Upload Safety:** Browser SPA sessions rely on HTTP-only `SameSite=lax` Sanctum cookies + CSRF protection (zero `localStorage` tokens), while stateless API clients use 1440-minute expiring Bearer tokens. Validate cover uploads by MIME type (`image/jpeg`, `image/png`, `image/webp`) and file size (`<= 2MB`), store them on the private `local` disk, and serve them through `CoverController` with `X-Content-Type-Options: nosniff`, draft access protection, `ETag`/`304`, and `COVER_SERVE_DRIVER` offloading (`php` | `x-accel` | `x-sendfile`).
- **Abuse, Queue & Audit Controls:** Keep NAT-safe dual-bucket rate limiting active (`auth`, `public-forms`, `checkout`), apply `SecurityHeadersMiddleware`, verify Stripe webhook signatures, dispatch promotion receipt emails asynchronously (`SendPromotionConfirmedEmailJob` via `afterCommit()`), keep admin inquiry replies synchronous (`502` on Brevo failure), and log admin inquiry replies to `admin_action_logs`.

---

## 4. Frontend Craft (Vue 3 + Tailwind CSS)

- **Composition API & Routing:** Use Vue 3 `<script setup>`, Pinia stores, and lazy-loaded Vue Router views with `beforeEach` role guards.
- **Editorial UI Standards:**
  - Maintain a consistent 4px spacing scale, clean `#FFFFFF` / `#F8FAFC` paper surfaces, `#0F172A` ink, and `#3B499B` primary accent.
  - Use `tabular-nums` for prices, durations, and dates; use Lucide line icons (`lucide-vue-next`) instead of emojis.
  - Provide clear inline field errors, empty states, loading indicators, and accessible focus/contrast states.
- **Browser Optimization:** Lazy-load route chunks so public visitors do not download dashboard code, and debounce live catalog search inputs (300 ms).

---

## 5. Documentation & Submission Standards

- **Tracked Markdown Files:** Only `README.md`, `agents.md`, and `guidelines.md` may be tracked in Git at the repository root.
- **Plain-Language `README.md`:** Explain BookBoost's public, author, and admin workflows, end-to-end architecture, performance optimizations, local setup steps, and seeded test credentials in clear, everyday human language.
