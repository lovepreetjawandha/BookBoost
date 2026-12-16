<?php

use App\Models\Book;
use App\Models\ContactInquiry;
use App\Models\Genre;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\Contracts\PaymentGatewayInterface;
use App\Services\PublicCatalogCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Fakes\FakePaymentGateway;

afterEach(function () {
    Cache::flush();
});

function createStressUser(string $role = User::ROLE_AUTHOR, string $name = 'Stress User', string $prefix = 'stress'): User
{
    $user = new User([
        'name' => $name,
        'email' => $prefix.'-'.uniqid('', true).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $user->role = $role;
    $user->save();

    return $user;
}

function createStressPlan(string $slugPrefix = 'stress-plan'): PromotionPlan
{
    return PromotionPlan::create([
        'name' => 'Stress Spotlight',
        'slug' => $slugPrefix.'-'.uniqid('', true),
        'price' => '49.00',
        'description' => 'Stress test promotion plan.',
        'duration_days' => 3,
        'active' => true,
        'all_genres' => true,
        'requires_free_book' => false,
        'cooldown_days' => 30,
    ]);
}

function createStressBook(User $author, array $overrides = []): Book
{
    return Book::create(array_merge([
        'user_id' => $author->id,
        'title' => 'Stress Book '.uniqid('', true),
        'description' => 'Stress test book description exceeding minimum validation length.',
        'cover_image' => null,
        'price' => '19.99',
        'status' => Book::STATUS_PUBLISHED,
    ], $overrides));
}

test('rate limiters return 429 after burst thresholds on auth, public-forms, and checkout', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    // 1. auth rate limiter (20/min per email + IP)
    for ($i = 0; $i < 20; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.201.1.10'])
            ->postJson('/api/auth/login', [
                'email' => 'burst-auth@bookboost.test',
                'password' => 'WrongPassword123!',
            ])
            ->assertStatus(401);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.201.1.10'])
        ->postJson('/api/auth/login', [
            'email' => 'burst-auth@bookboost.test',
            'password' => 'WrongPassword123!',
        ])
        ->assertStatus(429)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    // Separate IP is unaffected
    $this->withServerVariables(['REMOTE_ADDR' => '10.201.1.11'])
        ->postJson('/api/auth/login', [
            'email' => 'burst-auth@bookboost.test',
            'password' => 'WrongPassword123!',
        ])
        ->assertStatus(401);

    // 2. public-forms rate limiter (15/min per email + IP across newsletter & contact)
    for ($i = 0; $i < 15; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.201.2.10'])
            ->postJson('/api/public/newsletter', [
                'email' => 'burst-reader@bookboost.test',
            ])
            ->assertStatus($i === 0 ? 201 : 200);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.201.2.10'])
        ->postJson('/api/public/contact', [
            'name' => 'Throttled Reader',
            'email' => 'burst-reader@bookboost.test',
            'message' => 'This request should be throttled by public-forms limiter.',
        ])
        ->assertStatus(429)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    // Separate IP is unaffected
    $this->withServerVariables(['REMOTE_ADDR' => '10.201.2.11'])
        ->postJson('/api/public/newsletter', [
            'email' => 'burst-reader-other@bookboost.test',
        ])
        ->assertStatus(201);

    // 3. checkout rate limiter (15/min per authenticated user ID)
    $author = createStressUser(User::ROLE_AUTHOR, 'Checkout Burst Author', 'burst-author');
    $otherAuthor = createStressUser(User::ROLE_AUTHOR, 'Other Checkout Author', 'burst-other');
    $book = createStressBook($author);
    $otherBook = createStressBook($otherAuthor);
    $plan = createStressPlan('burst-plan');

    $authorToken = $author->createToken('test')->plainTextToken;
    $otherToken = $otherAuthor->createToken('test')->plainTextToken;
    $today = CarbonImmutable::today()->toDateString();

    $gateway->setDefaultStatus('requires_payment_method');

    $this->app['auth']->forgetGuards();
    for ($i = 0; $i < 15; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.201.3.10'])
            ->withToken($authorToken)
            ->postJson('/api/author/checkout', [
                'book_token' => $book->public_token,
                'plan_id' => $plan->id,
                'promotion_date' => $today,
            ])
            ->assertStatus(201);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.201.3.10'])
        ->withToken($authorToken)
        ->postJson('/api/author/checkout', [
            'book_token' => $book->public_token,
            'plan_id' => $plan->id,
            'promotion_date' => $today,
        ])
        ->assertStatus(429)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    // Another authenticated user on the same IP has an independent bucket
    $this->app['auth']->forgetGuards();
    $this->withServerVariables(['REMOTE_ADDR' => '10.201.3.10'])
        ->withToken($otherToken)
        ->postJson('/api/author/checkout', [
            'book_token' => $otherBook->public_token,
            'plan_id' => $plan->id,
            'promotion_date' => $today,
        ])
        ->assertStatus(201);
});

test('public catalog and admin endpoints maintain constant query counts with 12+ records (zero N+1)', function () {
    $admin = createStressUser(User::ROLE_ADMIN, 'Stress Admin', 'stress-admin');
    $plan = createStressPlan('nplus1-plan');
    $today = CarbonImmutable::today();

    for ($i = 1; $i <= 14; $i++) {
        $author = createStressUser(User::ROLE_AUTHOR, "Author {$i}", "nplus1-author-{$i}");
        $book = createStressBook($author, [
            'title' => "Catalog Stress Book {$i}",
        ]);

        PromotionOrder::create([
            'user_id' => $author->id,
            'book_id' => $book->id,
            'plan_id' => $plan->id,
            'promotion_date' => $today,
            'promotion_ends_at' => $today->addDays(3),
            'amount' => $plan->price,
            'status' => $i <= 6 ? PromotionOrder::STATUS_PAID : PromotionOrder::STATUS_PENDING,
            'stripe_payment_intent_id' => "pi_nplus1_{$i}_".uniqid('', true),
            'paid_at' => $i <= 6 ? now() : null,
        ]);

        $inquiry = new ContactInquiry([
            'name' => "Inquiry Sender {$i}",
            'email' => "inquiry-{$i}-".uniqid('', true).'@bookboost.test',
            'message' => "Stress test inquiry message number {$i} for N+1 query checking.",
        ]);
        $inquiry->status = $i % 2 === 0 ? ContactInquiry::STATUS_REPLIED : ContactInquiry::STATUS_PENDING;
        $inquiry->reply_message = $i % 2 === 0 ? "Reply {$i}" : null;
        $inquiry->replied_at = $i % 2 === 0 ? now() : null;
        $inquiry->replied_by = $i % 2 === 0 ? $admin->id : null;
        $inquiry->save();
    }

    // 1. Public books: cache miss <= 6 queries, cache hit === 0 queries
    PublicCatalogCache::forgetCatalog();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $publicMiss = $this->getJson('/api/public/books?per_page=15');
    $publicMissQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $publicMiss->assertOk();
    expect(count($publicMiss->json('data')))->toBeGreaterThanOrEqual(12)
        ->and(count($publicMissQueries))->toBeLessThanOrEqual(6);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $publicHit = $this->getJson('/api/public/books?per_page=15');
    $publicHitQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $publicHit->assertOk();
    expect($publicHitQueries)->toHaveCount(0);

    // 2. Admin endpoints with Sanctum::actingAs($admin) -> constant <= 5 queries
    Sanctum::actingAs($admin);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $authorsRes = $this->getJson('/api/admin/authors?per_page=15');
    $authorsQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $authorsRes->assertOk();
    expect(count($authorsRes->json('data')))->toBeGreaterThanOrEqual(14)
        ->and(count($authorsQueries))->toBeLessThanOrEqual(5);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $ordersRes = $this->getJson('/api/admin/orders?per_page=15');
    $ordersQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $ordersRes->assertOk();
    expect(count($ordersRes->json('data')))->toBeGreaterThanOrEqual(14)
        ->and(count($ordersQueries))->toBeLessThanOrEqual(5);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $inquiriesRes = $this->getJson('/api/admin/inquiries?per_page=15');
    $inquiriesQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $inquiriesRes->assertOk();
    expect(count($inquiriesRes->json('data')))->toBeGreaterThanOrEqual(14)
        ->and(count($inquiriesQueries))->toBeLessThanOrEqual(5);
});

test('catalog cache serves hits and invalidates when promotion order transitions to paid via confirm or webhook', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $author = createStressUser(User::ROLE_AUTHOR, 'Cache Invalidation Author', 'cache-inv');
    $plan = createStressPlan('cache-plan');

    // Clear books inside transaction so featured ranking is deterministic
    Book::query()->delete();

    $olderBookConfirm = createStressBook($author, [
        'title' => 'Confirm Promoted Older Book',
        'created_at' => now()->subDays(5),
    ]);
    $olderBookWebhook = createStressBook($author, [
        'title' => 'Webhook Promoted Older Book',
        'created_at' => now()->subDays(4),
    ]);
    createStressBook($author, [
        'title' => 'Unpromoted Newest Book',
        'created_at' => now(),
    ]);

    PublicCatalogCache::forgetCatalog();

    // Warm catalog & featured caches
    $this->getJson('/api/public/books?featured=1')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'Unpromoted Newest Book')
        ->assertJsonPath('data.0.is_featured', false);

    // Repeat call hits cache with 0 DB queries
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/public/books?featured=1')->assertOk();
    $cachedQueries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($cachedQueries)->toHaveCount(0);

    $authorToken = $author->createToken('test')->plainTextToken;
    $today = CarbonImmutable::today()->toDateString();

    // 1. Checkout + Confirm transition invalidates cache
    $checkoutOne = $this->withToken($authorToken)->postJson('/api/author/checkout', [
        'book_token' => $olderBookConfirm->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
    ])->assertCreated();

    $orderOneToken = $checkoutOne->json('data.order.public_token');
    $versionBeforeConfirm = PublicCatalogCache::version();

    $this->withToken($authorToken)->postJson("/api/author/orders/{$orderOneToken}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', PromotionOrder::STATUS_PAID);

    expect(PublicCatalogCache::version())->toBeGreaterThan($versionBeforeConfirm);

    // Cache miss re-queries DB and ranks newly confirmed book first
    DB::flushQueryLog();
    DB::enableQueryLog();
    $afterConfirmFeatured = $this->getJson('/api/public/books?featured=1');
    $afterConfirmQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $afterConfirmFeatured->assertOk()
        ->assertJsonPath('data.0.id', $olderBookConfirm->id)
        ->assertJsonPath('data.0.is_featured', true);
    expect(count($afterConfirmQueries))->toBeGreaterThan(0);

    // Next call hits warmed cache again
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/public/books?featured=1')->assertOk();
    $rewarmedQueries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($rewarmedQueries)->toHaveCount(0);

    // 2. Webhook transition also invalidates cache
    $checkoutTwo = $this->withToken($authorToken)->postJson('/api/author/checkout', [
        'book_token' => $olderBookWebhook->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
    ])->assertCreated();

    $intentTwoId = $checkoutTwo->json('data.order.stripe_payment_intent_id');
    $versionBeforeWebhook = PublicCatalogCache::version();

    $webhookPayload = json_encode([
        'id' => 'evt_cache_inv_1',
        'type' => 'payment_intent.succeeded',
        'data' => [
            'object' => [
                'id' => $intentTwoId,
                'status' => 'succeeded',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $webhookPayload)->assertOk();

    expect(PublicCatalogCache::version())->toBeGreaterThan($versionBeforeWebhook);

    $afterWebhookFeatured = $this->getJson('/api/public/books?featured=1')->assertOk();
    $featuredIds = collect($afterWebhookFeatured->json('data'))
        ->where('is_featured', true)
        ->pluck('id')
        ->all();

    expect($featuredIds)->toContain($olderBookConfirm->id, $olderBookWebhook->id);
});

test('confirm and webhook replays preserve idempotency, paid_at timestamp, and cache version', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $author = createStressUser(User::ROLE_AUTHOR, 'Replay Author', 'replay-author');
    $book = createStressBook($author, ['title' => 'Replay Idempotent Book']);
    $plan = createStressPlan('replay-plan');
    $token = $author->createToken('test')->plainTextToken;

    $checkoutRes = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $book->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertCreated();

    $orderId = $checkoutRes->json('data.order.id');
    $orderToken = $checkoutRes->json('data.order.public_token');
    $intentId = $checkoutRes->json('data.order.stripe_payment_intent_id');

    // Initial confirm transitions to paid
    $versionBefore = PublicCatalogCache::version();
    $this->withToken($token)->postJson("/api/author/orders/{$orderToken}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', PromotionOrder::STATUS_PAID);

    $order = PromotionOrder::findOrFail($orderId);
    $initialPaidAt = $order->paid_at?->toISOString();
    $versionAfterInitial = PublicCatalogCache::version();

    expect($initialPaidAt)->not->toBeNull()
        ->and($versionAfterInitial)->toBe($versionBefore + 1);

    // Replay confirm twice
    for ($i = 0; $i < 2; $i++) {
        $this->withToken($token)->postJson("/api/author/orders/{$orderToken}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', PromotionOrder::STATUS_PAID);
    }

    // Replay payment_intent.succeeded webhook twice
    $succeededPayload = json_encode([
        'id' => 'evt_replay_ok',
        'type' => 'payment_intent.succeeded',
        'data' => [
            'object' => [
                'id' => $intentId,
                'status' => 'succeeded',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    for ($i = 0; $i < 2; $i++) {
        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
        ], $succeededPayload)->assertOk();
    }

    // Out-of-order payment_intent.payment_failed webhook must not downgrade paid order
    $failedPayload = json_encode([
        'id' => 'evt_replay_fail',
        'type' => 'payment_intent.payment_failed',
        'data' => [
            'object' => [
                'id' => $intentId,
                'status' => 'requires_payment_method',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $failedPayload)->assertOk();

    $reloaded = PromotionOrder::findOrFail($orderId);
    expect(PromotionOrder::where('stripe_payment_intent_id', $intentId)->count())->toBe(1)
        ->and($reloaded->status)->toBe(PromotionOrder::STATUS_PAID)
        ->and($reloaded->paid_at?->toISOString())->toBe($initialPaidAt)
        ->and(PublicCatalogCache::version())->toBe($versionAfterInitial);
});

test('nat_safe_rate_limiters_isolate_distinct_emails_per_email_ip_bucket_while_enforcing_ip_ceiling', function () {
    // 1. Auth dual-bucket: 20 per (email + IP), 60 per IP ceiling
    for ($i = 0; $i < 20; $i++) {
        $email = $i % 2 === 0 ? 'alice@bookboost.test' : '  ALICE@BOOKBOOST.TEST ';
        $this->withServerVariables(['REMOTE_ADDR' => '10.201.4.10'])
            ->postJson('/api/auth/login', [
                'email' => $email,
                'password' => 'WrongPassword123!',
            ])
            ->assertStatus(401);
    }

    // 21st request for Alice on the same NAT IP is throttled
    $this->withServerVariables(['REMOTE_ADDR' => '10.201.4.10'])
        ->postJson('/api/auth/login', [
            'email' => 'alice@bookboost.test',
            'password' => 'WrongPassword123!',
        ])
        ->assertStatus(429);

    // Bob on the exact same NAT IP is isolated in his own (email + IP) bucket
    $this->withServerVariables(['REMOTE_ADDR' => '10.201.4.10'])
        ->postJson('/api/auth/login', [
            'email' => 'bob@bookboost.test',
            'password' => 'WrongPassword123!',
        ])
        ->assertStatus(401);

    // Exhaust the remaining IP ceiling (60 total allowed per IP: 21 already used on 10.201.4.10 -> 39 remaining)
    for ($i = 0; $i < 39; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.201.4.10'])
            ->postJson('/api/auth/login', [
                'email' => "nat-user-{$i}@bookboost.test",
                'password' => 'WrongPassword123!',
            ])
            ->assertStatus(401);
    }

    // 61st request on 10.201.4.10 hits the per-IP ceiling even with a brand-new email
    $this->withServerVariables(['REMOTE_ADDR' => '10.201.4.10'])
        ->postJson('/api/auth/login', [
            'email' => 'brand-new-nat-user@bookboost.test',
            'password' => 'WrongPassword123!',
        ])
        ->assertStatus(429);

    // 2. Public-forms dual-bucket: 15 per (email + IP), 60 per IP ceiling
    for ($i = 0; $i < 15; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.201.5.10'])
            ->postJson('/api/public/newsletter', [
                'email' => 'nat-reader-a@bookboost.test',
            ])
            ->assertStatus($i === 0 ? 201 : 200);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.201.5.10'])
        ->postJson('/api/public/newsletter', [
            'email' => 'nat-reader-a@bookboost.test',
        ])
        ->assertStatus(429);

    // Second reader on the same NAT IP is unaffected
    $this->withServerVariables(['REMOTE_ADDR' => '10.201.5.10'])
        ->postJson('/api/public/newsletter', [
            'email' => 'nat-reader-b@bookboost.test',
        ])
        ->assertStatus(201);

    // Exhaust remaining IP ceiling (16 used -> 44 remaining to reach 60/min IP ceiling)
    for ($i = 0; $i < 44; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.201.5.10'])
            ->postJson('/api/public/newsletter', [
                'email' => "nat-reader-pool-{$i}@bookboost.test",
            ])
            ->assertStatus(201);
    }

    // 61st request from same NAT IP hits IP ceiling even with a fresh email
    $this->withServerVariables(['REMOTE_ADDR' => '10.201.5.10'])
        ->postJson('/api/public/newsletter', [
            'email' => 'nat-reader-overflow@bookboost.test',
        ])
        ->assertStatus(429);
});

test('public_token_single_record_lookups_and_burst_reads_stay_constant_query_and_within_latency_budget', function () {
    Storage::fake('local');

    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $plan = createStressPlan('bench-plan');
    $today = CarbonImmutable::today();
    $targetBook = null;

    for ($i = 1; $i <= 15; $i++) {
        $author = createStressUser(User::ROLE_AUTHOR, "Bench Author {$i}", "bench-author-{$i}");
        $coverPath = "covers/bench-cover-{$i}-".uniqid('', true).'.png';
        Storage::disk('local')->put($coverPath, $pngBytes);

        $book = createStressBook($author, [
            'title' => "Benchmark Book {$i}",
            'cover_image' => $coverPath,
            'status' => Book::STATUS_PUBLISHED,
        ]);

        PromotionOrder::create([
            'user_id' => $author->id,
            'book_id' => $book->id,
            'plan_id' => $plan->id,
            'promotion_date' => $today,
            'promotion_ends_at' => $today->addDays(3),
            'amount' => $plan->price,
            'status' => PromotionOrder::STATUS_PAID,
            'stripe_payment_intent_id' => "pi_bench_{$i}_".uniqid('', true),
            'paid_at' => now(),
        ]);

        if ($i === 1) {
            $targetBook = $book;
        }
    }

    expect($targetBook)->not->toBeNull();

    // 1. Single public book lookup via public_token <= 5 DB queries
    DB::flushQueryLog();
    DB::enableQueryLog();
    $bookRes = $this->getJson("/api/public/books/{$targetBook->public_token}");
    $bookQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $bookRes->assertOk()
        ->assertJsonPath('data.public_token', $targetBook->public_token);
    expect(count($bookQueries))->toBeLessThanOrEqual(5);

    // 2. Public cover lookup via public_token <= 2 DB queries, returns ETag, and 304 on If-None-Match <= 2 DB queries
    DB::flushQueryLog();
    DB::enableQueryLog();
    $coverRes = $this->get("/api/public/covers/{$targetBook->public_token}");
    $coverQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $coverRes->assertOk()
        ->assertHeader('ETag');
    $etag = $coverRes->headers->get('ETag');
    expect($etag)->not->toBeNull()
        ->and(count($coverQueries))->toBeLessThanOrEqual(2);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $notModifiedRes = $this->withHeaders(['If-None-Match' => (string) $etag])
        ->get("/api/public/covers/{$targetBook->public_token}");
    $notModifiedQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $notModifiedRes->assertStatus(304);
    expect(count($notModifiedQueries))->toBeLessThanOrEqual(2);

    // 3. Warm featured catalog cache and run 50 consecutive burst reads within 3000ms budget
    PublicCatalogCache::forgetCatalog();
    $this->getJson('/api/public/books?featured=1')->assertOk();

    $featuredHitQueriesCount = 0;
    $startNs = hrtime(true);

    for ($i = 0; $i < 50; $i++) {
        $this->getJson("/api/public/books/{$targetBook->public_token}")->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/public/books?featured=1')->assertOk();
        $featuredHitQueriesCount += count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    $elapsedMs = (hrtime(true) - $startNs) / 1_000_000;

    expect($featuredHitQueriesCount)->toBe(0)
        ->and($elapsedMs)->toBeLessThan(3000.0);
});

test('promotion eligibility and admin genres endpoints maintain bounded query counts with 12+ genres, plans, and orders', function () {
    $admin = createStressUser(User::ROLE_ADMIN, 'Genre Query Admin', 'genre-q-admin');
    $author = createStressUser(User::ROLE_AUTHOR, 'Eligibility Query Author', 'elig-q-author');

    $genres = [];
    for ($i = 1; $i <= 16; $i++) {
        $genres[] = Genre::create([
            'name' => sprintf('Stress Genre %02d %s', $i, uniqid()),
            'slug' => sprintf('stress-genre-%02d-%s', $i, uniqid()),
            'active' => $i <= 14,
        ]);
    }

    $targetBook = createStressBook($author, [
        'genre_id' => $genres[0]->id,
        'title' => 'Eligibility Query Budget Book',
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    // Seed additional books across genres so admin genre counts are non-trivial
    foreach (array_slice($genres, 0, 8) as $index => $genre) {
        createStressBook($author, [
            'genre_id' => $genre->id,
            'title' => "Genre Book {$index}",
        ]);
    }

    $plans = [];
    for ($i = 1; $i <= 12; $i++) {
        $plan = PromotionPlan::create([
            'name' => "Stress Plan {$i}",
            'slug' => "stress-elig-plan-{$i}-".uniqid('', true),
            'price' => '25.00',
            'description' => "Eligibility query budget test plan {$i}.",
            'duration_days' => 1,
            'active' => true,
            'all_genres' => $i % 3 === 0,
            'requires_free_book' => $i % 4 === 0,
            'allowed_weekdays' => $i % 5 === 0 ? [1] : null,
            'cooldown_days' => 30,
        ]);

        if (! $plan->all_genres) {
            $plan->genres()->sync([$genres[0]->id, $genres[1]->id, $genres[2]->id]);
        }

        $plans[] = $plan;
    }

    $today = CarbonImmutable::today();
    for ($i = 1; $i <= 14; $i++) {
        $orderDate = $today->addDays($i * 35);
        $plan = $plans[$i % count($plans)];

        PromotionOrder::create([
            'user_id' => $author->id,
            'book_id' => $targetBook->id,
            'plan_id' => $plan->id,
            'promotion_date' => $orderDate,
            'promotion_ends_at' => $orderDate->addDays($plan->duration_days),
            'amount' => $plan->price,
            'status' => match ($i % 3) {
                0 => PromotionOrder::STATUS_PAID,
                1 => PromotionOrder::STATUS_FAILED,
                default => PromotionOrder::STATUS_PENDING,
            },
            'stripe_payment_intent_id' => "pi_elig_q_{$i}_".uniqid('', true),
            'paid_at' => $i % 3 === 0 ? now() : null,
            'expires_at' => $i % 3 === 2 ? now()->addMinutes(20) : null,
        ]);
    }

    // 1. Author promotion-eligibility endpoint <= 8 queries
    Sanctum::actingAs($author);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $eligRes = $this->getJson("/api/author/books/{$targetBook->public_token}/promotion-eligibility");
    $eligQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $eligRes->assertOk()
        ->assertJsonStructure([
            'success',
            'data' => ['server_today', 'book', 'plans', 'blocked_windows'],
            'error',
            'meta',
        ]);

    expect(count($eligRes->json('data.plans')))->toBeGreaterThanOrEqual(12)
        ->and(count($eligQueries))->toBeLessThanOrEqual(8);

    // 2. Admin genres listing <= 8 queries
    $this->app['auth']->forgetGuards();
    Sanctum::actingAs($admin);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $genresRes = $this->getJson('/api/admin/genres');
    $genresQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $genresRes->assertOk();

    expect(count($genresRes->json('data')))->toBeGreaterThanOrEqual(16)
        ->and(count($genresQueries))->toBeLessThanOrEqual(8);
});

test('burst checkout simulation on the same book enforces option b supersession and 30-day paid lock', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);
    $gateway->setDefaultStatus('requires_payment_method');

    // Raise checkout throttle for this burst-logic test so all sequential calls reach CreatePromotionOrderAction
    config()->set('bookboost.rate_limits.checkout', 50);

    $author = createStressUser(User::ROLE_AUTHOR, 'Burst Supersede Author', 'burst-sup');
    $genre = Genre::firstOrCreate(['slug' => 'romance'], ['name' => 'Romance', 'active' => true]);
    $book = createStressBook($author, [
        'genre_id' => $genre->id,
        'title' => 'Burst Checkout Supersession Book',
        'price' => '14.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);
    $plan = createStressPlan('burst-sup-plan');
    $token = $author->createToken('test')->plainTextToken;
    $today = CarbonImmutable::today();

    $lastIntentId = null;

    // 1. Rapid unpaid burst: Option B supersedes prior unpaid pending order every time
    for ($i = 0; $i < 10; $i++) {
        $res = $this->withToken($token)->postJson('/api/author/checkout', [
            'book_token' => $book->public_token,
            'plan_id' => $plan->id,
            'promotion_date' => $today->addDays($i)->toDateString(),
        ]);

        $res->assertCreated();
        $lastIntentId = $res->json('data.order.stripe_payment_intent_id');

        $pendingCount = PromotionOrder::query()
            ->where('book_id', $book->id)
            ->where('status', PromotionOrder::STATUS_PENDING)
            ->count();
        $failedCount = PromotionOrder::query()
            ->where('book_id', $book->id)
            ->where('status', PromotionOrder::STATUS_FAILED)
            ->count();

        expect($pendingCount)->toBe(1)
            ->and($failedCount)->toBe($i)
            ->and($gateway->getCancelledIntents())->toHaveCount($i);
    }

    // 2. Simulate PaymentIntent succeeding right before another burst checkout arrives:
    // CreatePromotionOrderAction must reconcile the pending order to paid and block the new checkout with 422
    expect($lastIntentId)->not->toBeNull();
    $gateway->setIntentStatus((string) $lastIntentId, 'succeeded');

    $paidAnchorDate = $today->addDays(9);
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $book->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => $paidAnchorDate->addDays(5)->toDateString(),
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['promotion_date']]);

    expect(PromotionOrder::where('book_id', $book->id)->where('status', PromotionOrder::STATUS_PAID)->count())->toBe(1)
        ->and(PromotionOrder::where('book_id', $book->id)->where('status', PromotionOrder::STATUS_PENDING)->count())->toBe(0);

    // 3. Subsequent checkouts within the 30-day cooldown window all fail 422 with zero duplicate paid or pending orders
    foreach ([0, 14, 29] as $offset) {
        $this->withToken($token)->postJson('/api/author/checkout', [
            'book_token' => $book->public_token,
            'plan_id' => $plan->id,
            'promotion_date' => $paidAnchorDate->addDays($offset)->toDateString(),
        ])->assertStatus(422);
    }

    expect(PromotionOrder::where('book_id', $book->id)->where('status', PromotionOrder::STATUS_PAID)->count())->toBe(1)
        ->and(PromotionOrder::where('book_id', $book->id)->where('status', PromotionOrder::STATUS_PENDING)->count())->toBe(0);

    // 4. Once 30 days have passed since $paidAnchorDate, checkout succeeds cleanly
    try {
        CarbonImmutable::setTestNow($paidAnchorDate->addDays(30));
        $this->withToken($token)->postJson('/api/author/checkout', [
            'book_token' => $book->public_token,
            'plan_id' => $plan->id,
            'promotion_date' => $paidAnchorDate->addDays(30)->toDateString(),
        ])->assertCreated();

        expect(PromotionOrder::where('book_id', $book->id)->where('status', PromotionOrder::STATUS_PAID)->count())->toBe(1)
            ->and(PromotionOrder::where('book_id', $book->id)->where('status', PromotionOrder::STATUS_PENDING)->count())->toBe(1);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('throttle checkout enforces 429 ceiling across checkout, order cancel, and promotion eligibility', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);
    $gateway->setDefaultStatus('requires_payment_method');

    $genre = Genre::firstOrCreate(['slug' => 'romance'], ['name' => 'Romance', 'active' => true]);
    $plan = createStressPlan('throttle-429-plan');
    $today = CarbonImmutable::today()->toDateString();

    // 1. Exhaust throttle:checkout on /api/author/checkout
    $checkoutAuthor = createStressUser(User::ROLE_AUTHOR, 'Throttle Checkout Author', 'thr-chk');
    $checkoutBook = createStressBook($checkoutAuthor, ['genre_id' => $genre->id]);
    $checkoutToken = $checkoutAuthor->createToken('test')->plainTextToken;

    $this->app['auth']->forgetGuards();
    for ($i = 0; $i < 15; $i++) {
        $this->withToken($checkoutToken)->postJson('/api/author/checkout', [
            'book_token' => $checkoutBook->public_token,
            'plan_id' => $plan->id,
            'promotion_date' => $today,
        ])->assertCreated();
    }

    $checkout429 = $this->withToken($checkoutToken)->postJson('/api/author/checkout', [
        'book_token' => $checkoutBook->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
    ]);
    $checkout429->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '15')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After')
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    // 2. Exhaust throttle:checkout and verify 429 on /api/author/orders/{order}/cancel
    $cancelAuthor = createStressUser(User::ROLE_AUTHOR, 'Throttle Cancel Author', 'thr-can');
    $cancelBook = createStressBook($cancelAuthor, ['genre_id' => $genre->id]);
    $cancelToken = $cancelAuthor->createToken('test')->plainTextToken;

    $this->app['auth']->forgetGuards();
    $orderRes = $this->withToken($cancelToken)->postJson('/api/author/checkout', [
        'book_token' => $cancelBook->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
    ])->assertCreated();
    $orderToken = $orderRes->json('data.order.public_token');

    for ($i = 0; $i < 14; $i++) {
        $this->withToken($cancelToken)
            ->getJson("/api/author/books/{$cancelBook->public_token}/promotion-eligibility")
            ->assertOk();
    }

    $cancel429 = $this->withToken($cancelToken)
        ->postJson("/api/author/orders/{$orderToken}/cancel");
    $cancel429->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '15')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After')
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    expect(PromotionOrder::where('public_token', $orderToken)->value('status'))
        ->toBe(PromotionOrder::STATUS_PENDING);

    // 3. Exhaust throttle:checkout and verify 429 on /api/author/books/{book}/promotion-eligibility
    $eligAuthor = createStressUser(User::ROLE_AUTHOR, 'Throttle Eligibility Author', 'thr-elig');
    $eligBook = createStressBook($eligAuthor, ['genre_id' => $genre->id]);
    $eligToken = $eligAuthor->createToken('test')->plainTextToken;

    $this->app['auth']->forgetGuards();
    for ($i = 0; $i < 15; $i++) {
        $this->withToken($eligToken)
            ->getJson("/api/author/books/{$eligBook->public_token}/promotion-eligibility")
            ->assertOk();
    }

    $this->withToken($eligToken)
        ->getJson("/api/author/books/{$eligBook->public_token}/promotion-eligibility")
        ->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '15')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After')
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    // 4. Separate author remains unaffected
    $otherAuthor = createStressUser(User::ROLE_AUTHOR, 'Throttle Isolated Author', 'thr-iso');
    $otherBook = createStressBook($otherAuthor, ['genre_id' => $genre->id]);
    $otherToken = $otherAuthor->createToken('test')->plainTextToken;

    $this->app['auth']->forgetGuards();
    $this->withToken($otherToken)
        ->getJson("/api/author/books/{$otherBook->public_token}/promotion-eligibility")
        ->assertOk();
});
