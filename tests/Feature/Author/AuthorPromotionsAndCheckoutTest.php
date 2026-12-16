<?php

use App\Exceptions\BrevoDeliveryException;
use App\Jobs\SendPromotionConfirmedEmailJob;
use App\Models\Book;
use App\Models\Genre;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\BrevoMailerService;
use App\Services\Contracts\PaymentGatewayInterface;
use App\Services\PublicCatalogCache;
use App\Services\StripePaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakePaymentGateway;

function createCheckoutTestUser(string $role = User::ROLE_AUTHOR, string $name = 'Checkout Author', string $prefix = 'promo-user'): User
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

/**
 * Ensure canonical test genres exist within the current transaction.
 *
 * @return array<string, Genre>
 */
function ensureCheckoutTestGenres(): array
{
    $definitions = [
        ['name' => 'Romance', 'slug' => 'romance'],
        ['name' => 'Horror', 'slug' => 'horror'],
        ['name' => "Children's", 'slug' => 'childrens'],
        ['name' => 'Fantasy', 'slug' => 'fantasy'],
    ];

    $genres = [];
    foreach ($definitions as $genreData) {
        $genres[$genreData['slug']] = Genre::updateOrCreate(
            ['slug' => $genreData['slug']],
            [
                'name' => $genreData['name'],
                'active' => true,
            ]
        );
    }

    return $genres;
}

function createCheckoutTestBook(User $author, array $overrides = []): Book
{
    $genres = ensureCheckoutTestGenres();

    return Book::create(array_merge([
        'user_id' => $author->id,
        'genre_id' => $genres['romance']->id,
        'title' => 'Checkout Book '.uniqid('', true),
        'description' => 'A well-crafted book ready for promotional campaign testing.',
        'cover_image' => null,
        'price' => '16.99',
        'status' => Book::STATUS_PUBLISHED,
    ], $overrides));
}

/**
 * Ensure the 4 canonical promotion plans exist within the current test transaction.
 *
 * @return array<string, PromotionPlan>
 */
function ensureFourPromotionPlans(): array
{
    $genres = ensureCheckoutTestGenres();
    $canonicalSlugs = [
        'pillowtalkbooks',
        '13-horror-street',
        'momma-says-read',
        'perma-free',
    ];

    PromotionPlan::query()
        ->whereNotIn('slug', $canonicalSlugs)
        ->update(['active' => false]);

    $definitions = [
        [
            'attributes' => [
                'name' => 'Pillowtalkbooks',
                'slug' => 'pillowtalkbooks',
                'price' => '19.00',
                'duration_days' => 1,
                'description' => 'Single-day Romance spotlight featured across our Romance reader digest and homepage showcase.',
                'active' => true,
                'all_genres' => false,
                'requires_free_book' => false,
                'allowed_weekdays' => null,
                'cooldown_days' => 30,
            ],
            'genre_ids' => [$genres['romance']->id],
        ],
        [
            'attributes' => [
                'name' => '13 Horror Street',
                'slug' => '13-horror-street',
                'price' => '29.00',
                'duration_days' => 1,
                'description' => 'Single-day Horror feature placing chilling reads in front of dedicated horror subscribers.',
                'active' => true,
                'all_genres' => false,
                'requires_free_book' => false,
                'allowed_weekdays' => null,
                'cooldown_days' => 30,
            ],
            'genre_ids' => [$genres['horror']->id],
        ],
        [
            'attributes' => [
                'name' => 'Momma Says Read',
                'slug' => 'momma-says-read',
                'price' => '25.00',
                'duration_days' => 1,
                'description' => "Monday-only Children's book showcase curated for parents, educators, and young readers.",
                'active' => true,
                'all_genres' => false,
                'requires_free_book' => false,
                'allowed_weekdays' => [1],
                'cooldown_days' => 30,
            ],
            'genre_ids' => [$genres['childrens']->id],
        ],
        [
            'attributes' => [
                'name' => 'Perma Free',
                'slug' => 'perma-free',
                'price' => '15.00',
                'duration_days' => 1,
                'description' => 'Tuesday-only showcase for permanently free ($0.00) titles across all genres.',
                'active' => true,
                'all_genres' => true,
                'requires_free_book' => true,
                'allowed_weekdays' => [2],
                'cooldown_days' => 30,
            ],
            'genre_ids' => [],
        ],
    ];

    $plans = [];
    foreach ($definitions as $definition) {
        $planData = $definition['attributes'];
        $plan = PromotionPlan::updateOrCreate(
            ['slug' => $planData['slug']],
            $planData
        );
        $plan->genres()->sync($definition['genre_ids']);
        $plans[$planData['slug']] = $plan;
    }

    return $plans;
}

test('author_can_list_four_plans_and_initiate_checkout_with_server_derived_amount', function () {
    expect($this->app->make(PaymentGatewayInterface::class))->toBeInstanceOf(StripePaymentService::class);

    config()->set('services.stripe.key', 'pk_fake_bookboost_123');
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Elena Checkout', 'elena-checkout');
    $admin = createCheckoutTestUser(User::ROLE_ADMIN, 'Admin Blocker', 'admin-checkout');
    $book = createCheckoutTestBook($author, [
        'title' => 'Harbor Lights',
        'cover_image' => 'covers/harbor-lights.png',
    ]);

    $authorToken = $author->createToken('test')->plainTextToken;
    $adminToken = $admin->createToken('test')->plainTextToken;

    // Unauthenticated & admin access blocked
    $this->getJson('/api/author/promotions')->assertStatus(401);
    $this->withToken($adminToken)->getJson('/api/author/promotions')->assertStatus(403);
    $this->withToken($adminToken)->getJson('/api/author/my-promotions')->assertStatus(403);

    $this->app['auth']->forgetGuards();

    // Author lists active promotion plans
    $plansResponse = $this->withToken($authorToken)->getJson('/api/author/promotions');
    $plansResponse->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
        ]);

    $planSlugs = collect($plansResponse->json('data'))->pluck('slug')->all();
    expect($plansResponse->json('data'))->toHaveCount(4)
        ->and($planSlugs)->toContain(
            'pillowtalkbooks',
            '13-horror-street',
            'momma-says-read',
            'perma-free'
        );

    $plansBySlug = collect($plansResponse->json('data'))->keyBy('slug');
    expect($plansBySlug['pillowtalkbooks']['all_genres'])->toBeFalse()
        ->and($plansBySlug['pillowtalkbooks']['requires_free_book'])->toBeFalse()
        ->and($plansBySlug['pillowtalkbooks']['allowed_weekdays'])->toBeNull()
        ->and($plansBySlug['pillowtalkbooks']['cooldown_days'])->toBe(30)
        ->and(collect($plansBySlug['pillowtalkbooks']['allowed_genres'])->pluck('slug')->all())->toBe(['romance'])
        ->and($plansBySlug['momma-says-read']['allowed_weekdays'])->toBe([1])
        ->and($plansBySlug['perma-free']['all_genres'])->toBeTrue()
        ->and($plansBySlug['perma-free']['requires_free_book'])->toBeTrue()
        ->and($plansBySlug['perma-free']['allowed_weekdays'])->toBe([2])
        ->and($plansBySlug['perma-free']['allowed_genres'])->toBe([]);

    $romancePlan = $plans['pillowtalkbooks'];
    $today = CarbonImmutable::today();

    // Initiate checkout
    $checkoutResponse = $this->withToken($authorToken)->postJson('/api/author/checkout', [
        'book_token' => $book->public_token,
        'plan_id' => $romancePlan->id,
        'promotion_date' => $today->toDateString(),
    ]);

    $checkoutResponse->assertCreated()
        ->assertJson([
            'success' => true,
            'data' => [
                'order' => [
                    'book_id' => $book->id,
                    'plan_id' => $romancePlan->id,
                    'promotion_date' => $today->toDateString(),
                    'promotion_ends_at' => $today->addDays(1)->toDateString(),
                    'amount' => '19.00',
                    'status' => PromotionOrder::STATUS_PENDING,
                    'book' => [
                        'id' => $book->id,
                        'public_token' => $book->public_token,
                        'title' => 'Harbor Lights',
                        'cover_url' => "/api/public/covers/{$book->public_token}",
                    ],
                ],
                'publishable_key' => 'pk_fake_bookboost_123',
            ],
            'error' => null,
            'meta' => null,
        ]);

    $orderId = $checkoutResponse->json('data.order.id');
    $orderToken = $checkoutResponse->json('data.order.public_token');
    $intentId = $checkoutResponse->json('data.order.stripe_payment_intent_id');
    $clientSecret = $checkoutResponse->json('data.client_secret');

    expect($orderId)->toBeInt()
        ->and($orderToken)->toMatch('/^[A-Za-z0-9]{24}$/')
        ->and($intentId)->toStartWith('pi_fake_')
        ->and($clientSecret)->toContain($intentId)
        ->and(PromotionOrder::findOrFail($orderId)->expires_at)->not->toBeNull();

    $createdIntents = $gateway->getCreatedIntents();
    expect($createdIntents)->toHaveCount(1)
        ->and($createdIntents[0]['amount_cents'])->toBe(1900)
        ->and($createdIntents[0]['currency'])->toBe('usd')
        ->and($createdIntents[0]['metadata']['order_id'])->toBe((string) $orderId)
        ->and($createdIntents[0]['metadata']['book_id'])->toBe((string) $book->id)
        ->and($createdIntents[0]['metadata']['plan_id'])->toBe((string) $romancePlan->id)
        ->and($createdIntents[0]['metadata']['user_id'])->toBe((string) $author->id);

    // Author lists own promotions with zero N+1
    DB::flushQueryLog();
    DB::enableQueryLog();
    $myPromotionsResponse = $this->withToken($authorToken)->getJson('/api/author/my-promotions');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $myPromotionsResponse->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
        ])
        ->assertJsonStructure([
            'success',
            'data' => [
                [
                    'id',
                    'public_token',
                    'promotion_date',
                    'promotion_ends_at',
                    'amount',
                    'status',
                    'book' => ['id', 'public_token', 'title', 'cover_url'],
                    'plan' => ['id', 'name', 'slug', 'duration_days'],
                ],
            ],
            'error',
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        ]);

    expect(collect($myPromotionsResponse->json('data'))->pluck('id')->all())->toContain($orderId)
        ->and(count($queries))->toBeLessThanOrEqual(6);
});

test('client_supplied_amount_is_ignored_and_draft_book_is_blocked_with_422', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $genres = ensureCheckoutTestGenres();
    $horrorPlan = $plans['13-horror-street'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Tamper Tester', 'tamper');
    $token = $author->createToken('test')->plainTextToken;

    $publishedBook = createCheckoutTestBook($author, [
        'status' => Book::STATUS_PUBLISHED,
        'genre_id' => $genres['horror']->id,
    ]);
    $draftBook = createCheckoutTestBook($author, [
        'status' => Book::STATUS_DRAFT,
        'genre_id' => $genres['horror']->id,
    ]);
    $inactivePlan = PromotionPlan::create([
        'name' => 'Retired Plan',
        'slug' => 'retired-plan-'.uniqid('', true),
        'price' => '29.00',
        'description' => 'Inactive plan for testing.',
        'duration_days' => 2,
        'active' => false,
        'all_genres' => true,
    ]);

    $today = CarbonImmutable::today()->toDateString();

    // Tampered client amount is ignored; server derives $29.00 (2900 cents)
    $response = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $publishedBook->public_token,
        'plan_id' => $horrorPlan->id,
        'promotion_date' => $today,
        'amount' => '0.01',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.order.amount', '29.00');

    $orderId = $response->json('data.order.id');
    expect((string) PromotionOrder::findOrFail($orderId)->amount)->toBe('29.00')
        ->and($gateway->getCreatedIntents()[0]['amount_cents'])->toBe(2900);

    // Draft book is blocked with 422
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $draftBook->public_token,
        'plan_id' => $horrorPlan->id,
        'promotion_date' => $today,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['book_token']])
        ->assertJson(['success' => false]);

    expect(PromotionOrder::where('book_id', $draftBook->id)->count())->toBe(0);

    // Inactive plan is blocked with 422
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $publishedBook->public_token,
        'plan_id' => $inactivePlan->id,
        'promotion_date' => $today,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['plan_id']])
        ->assertJson(['success' => false]);
});

test('author_cannot_checkout_for_another_authors_book_or_confirm_another_authors_order', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $plan = $plans['pillowtalkbooks'];

    $owner = createCheckoutTestUser(User::ROLE_AUTHOR, 'Owner Author', 'owner-idor');
    $intruder = createCheckoutTestUser(User::ROLE_AUTHOR, 'Intruder Author', 'intruder-idor');

    $ownersBook = createCheckoutTestBook($owner, ['status' => Book::STATUS_PUBLISHED]);
    $ownersOrder = PromotionOrder::create([
        'user_id' => $owner->id,
        'book_id' => $ownersBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDay(),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_owner_'.uniqid('', true),
    ]);

    $intruderToken = $intruder->createToken('test')->plainTextToken;

    $this->withToken($intruderToken)->postJson('/api/author/checkout', [
        'book_token' => $ownersBook->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])
        ->assertStatus(403)
        ->assertJson(['success' => false, 'data' => null]);

    $this->withToken($intruderToken)->postJson("/api/author/orders/{$ownersOrder->public_token}/confirm")
        ->assertStatus(403)
        ->assertJson(['success' => false, 'data' => null]);

    // Intruder's my-promotions must not expose owner's order
    $intruderPromotions = $this->withToken($intruderToken)->getJson('/api/author/my-promotions')
        ->assertOk();
    expect(collect($intruderPromotions->json('data'))->pluck('id')->all())->not->toContain($ownersOrder->id);

    expect($ownersOrder->fresh()->status)->toBe(PromotionOrder::STATUS_PENDING)
        ->and($gateway->getCreatedIntents())->toHaveCount(0);
});

test('past_promotion_date_is_rejected', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $plan = $plans['pillowtalkbooks'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Date Tester', 'past-date');
    $book = createCheckoutTestBook($author);
    $token = $author->createToken('test')->plainTextToken;

    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $book->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::yesterday()->toDateString(),
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['promotion_date']])
        ->assertJson(['success' => false]);

    expect(PromotionOrder::where('book_id', $book->id)->count())->toBe(0)
        ->and($gateway->getCreatedIntents())->toHaveCount(0);
});

test('confirm_endpoint_verifies_intent_with_gateway_and_is_idempotent', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $plan = $plans['pillowtalkbooks'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Confirm Author', 'confirm-flow');
    $book = createCheckoutTestBook($author, ['title' => 'Promoted After Confirm']);
    $token = $author->createToken('test')->plainTextToken;

    $checkoutResponse = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $book->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertCreated();

    $orderId = $checkoutResponse->json('data.order.id');
    $orderToken = $checkoutResponse->json('data.order.public_token');
    $intentId = $checkoutResponse->json('data.order.stripe_payment_intent_id');

    // Non-succeeded PaymentIntent must not mark order paid
    $gateway->setIntentStatus($intentId, 'requires_payment_method');

    $this->withToken($token)->postJson("/api/author/orders/{$orderToken}/confirm")
        ->assertStatus(422)
        ->assertJson(['success' => false, 'data' => null]);

    $pendingOrder = PromotionOrder::findOrFail($orderId);
    expect($pendingOrder->status)->toBe(PromotionOrder::STATUS_PENDING)
        ->and($pendingOrder->paid_at)->toBeNull();

    // Succeeded PaymentIntent transitions order to paid and invalidates catalog cache
    $gateway->setIntentStatus($intentId, 'succeeded');
    $versionBeforeConfirm = PublicCatalogCache::version();

    $confirmOne = $this->withToken($token)->postJson("/api/author/orders/{$orderToken}/confirm");
    $confirmOne->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'id' => $orderId,
                'public_token' => $orderToken,
                'status' => PromotionOrder::STATUS_PAID,
            ],
            'error' => null,
        ]);

    $paidOrder = PromotionOrder::findOrFail($orderId);
    $firstPaidAt = $paidOrder->paid_at?->toISOString();
    $versionAfterFirstConfirm = PublicCatalogCache::version();

    expect($paidOrder->status)->toBe(PromotionOrder::STATUS_PAID)
        ->and($firstPaidAt)->not->toBeNull()
        ->and($versionAfterFirstConfirm)->toBeGreaterThan($versionBeforeConfirm);

    // Repeat confirm call is idempotent
    $confirmTwo = $this->withToken($token)->postJson("/api/author/orders/{$orderToken}/confirm");
    $confirmTwo->assertOk()
        ->assertJsonPath('data.status', PromotionOrder::STATUS_PAID);

    $paidOrderAfterSecond = PromotionOrder::findOrFail($orderId);
    expect($paidOrderAfterSecond->paid_at?->toISOString())->toBe($firstPaidAt)
        ->and(PublicCatalogCache::version())->toBe($versionAfterFirstConfirm);

    // Public catalog now ranks the confirmed promoted book as featured
    $featuredResponse = $this->getJson('/api/public/books?featured=1')->assertOk();
    $featuredBookIds = collect($featuredResponse->json('data'))->pluck('id')->all();
    expect($featuredBookIds)->toContain($book->id);
});

test('stripe_webhook_rejects_invalid_signature_with_400_and_marks_paid_idempotently_on_valid_signature', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $plan = $plans['pillowtalkbooks'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Webhook Author', 'webhook-flow');
    $bookOne = createCheckoutTestBook($author, ['title' => 'Webhook Success Book']);
    $bookTwo = createCheckoutTestBook($author, ['title' => 'Webhook Failure Book']);

    $pendingOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $bookOne->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDay(),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_webhook_ok_'.uniqid('', true),
    ]);

    $failingOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $bookTwo->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDay(),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_webhook_fail_'.uniqid('', true),
    ]);

    $succeededPayload = json_encode([
        'id' => 'evt_test_succeeded_1',
        'type' => 'payment_intent.succeeded',
        'data' => [
            'object' => [
                'id' => $pendingOrder->stripe_payment_intent_id,
                'status' => 'succeeded',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    // 1. Invalid signature -> 400
    $gateway->failSignatureVerification(true);
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=bad_signature',
    ], $succeededPayload)
        ->assertStatus(400)
        ->assertJson(['success' => false, 'data' => null]);

    expect($pendingOrder->fresh()->status)->toBe(PromotionOrder::STATUS_PENDING);

    // 2. Malformed JSON payload -> 400
    $gateway->failSignatureVerification(false);
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], '{invalid-json')
        ->assertStatus(400)
        ->assertJson(['success' => false, 'data' => null]);

    // 3. Valid signature marks pending order paid and bumps catalog cache
    $versionBeforeWebhook = PublicCatalogCache::version();
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $succeededPayload)
        ->assertOk()
        ->assertJson([
            'success' => true,
            'data' => ['received' => true],
            'error' => null,
        ]);

    $pendingOrder->refresh();
    $paidAtAfterFirst = $pendingOrder->paid_at?->toISOString();
    $versionAfterFirstWebhook = PublicCatalogCache::version();

    expect($pendingOrder->status)->toBe(PromotionOrder::STATUS_PAID)
        ->and($paidAtAfterFirst)->not->toBeNull()
        ->and($versionAfterFirstWebhook)->toBeGreaterThan($versionBeforeWebhook);

    // 4. Duplicate payment_intent.succeeded webhook is idempotent
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $succeededPayload)
        ->assertOk()
        ->assertJson(['success' => true, 'data' => ['received' => true]]);

    $pendingOrder->refresh();
    expect($pendingOrder->status)->toBe(PromotionOrder::STATUS_PAID)
        ->and($pendingOrder->paid_at?->toISOString())->toBe($paidAtAfterFirst)
        ->and(PublicCatalogCache::version())->toBe($versionAfterFirstWebhook);

    // 5. payment_intent.payment_failed marks pending order failed
    $failedPayload = json_encode([
        'id' => 'evt_test_failed_1',
        'type' => 'payment_intent.payment_failed',
        'data' => [
            'object' => [
                'id' => $failingOrder->stripe_payment_intent_id,
                'status' => 'requires_payment_method',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $failedPayload)
        ->assertOk()
        ->assertJson(['success' => true, 'data' => ['received' => true]]);

    expect($failingOrder->fresh()->status)->toBe(PromotionOrder::STATUS_FAILED);

    // 6. payment_intent.payment_failed never downgrades an already paid order
    $downgradePayload = json_encode([
        'id' => 'evt_test_failed_2',
        'type' => 'payment_intent.payment_failed',
        'data' => [
            'object' => [
                'id' => $pendingOrder->stripe_payment_intent_id,
                'status' => 'requires_payment_method',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $downgradePayload)->assertOk();

    expect($pendingOrder->fresh()->status)->toBe(PromotionOrder::STATUS_PAID);

    // 7. Real StripePaymentService HMAC signature verification
    config()->set('services.stripe.webhook_secret', 'fake-stripe-webhook-secret');
    $stripeService = new StripePaymentService;
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$succeededPayload}", 'fake-stripe-webhook-secret');
    $verifiedEvent = $stripeService->constructWebhookEvent($succeededPayload, "t={$timestamp},v1={$signature}");
    expect($verifiedEvent->type)->toBe('payment_intent.succeeded')
        ->and($verifiedEvent->data->object->id)->toBe($pendingOrder->stripe_payment_intent_id);
});

test('confirm_promotion_order_checks_gateway_outside_database_transaction_and_short_circuits_when_paid', function () {
    $baselineTransactionLevel = DB::transactionLevel();
    $gatewayCalls = [];

    $spyGateway = new class($baselineTransactionLevel, $gatewayCalls) extends FakePaymentGateway
    {
        /** @var array<int, array{intent_id: string, tx_level: int}> */
        private array $calls;

        public function __construct(private readonly int $baselineLevel, array &$callsRef)
        {
            $this->calls = &$callsRef;
        }

        public function retrievePaymentIntentStatus(string $intentId): string
        {
            $this->calls[] = [
                'intent_id' => $intentId,
                'tx_level' => DB::transactionLevel(),
            ];

            return parent::retrievePaymentIntentStatus($intentId);
        }
    };

    $this->app->instance(PaymentGatewayInterface::class, $spyGateway);

    $plans = ensureFourPromotionPlans();
    $plan = $plans['pillowtalkbooks'];
    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Lock Order Author', 'lock-order');
    $book = createCheckoutTestBook($author, ['title' => 'Lock-Free Gateway Book']);
    $token = $author->createToken('test')->plainTextToken;

    $checkoutResponse = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $book->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertCreated();

    $orderToken = $checkoutResponse->json('data.order.public_token');
    $intentId = $checkoutResponse->json('data.order.stripe_payment_intent_id');
    $spyGateway->setIntentStatus($intentId, 'succeeded');

    $this->withToken($token)->postJson("/api/author/orders/{$orderToken}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', PromotionOrder::STATUS_PAID);

    expect($gatewayCalls)->toHaveCount(1)
        ->and($gatewayCalls[0]['intent_id'])->toBe($intentId)
        ->and($gatewayCalls[0]['tx_level'])->toBe($baselineTransactionLevel);

    // Subsequent confirm when order is already paid short-circuits before calling gateway
    $this->withToken($token)->postJson("/api/author/orders/{$orderToken}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', PromotionOrder::STATUS_PAID);

    expect($gatewayCalls)->toHaveCount(1);
});

test('confirm_and_webhook_dispatch_queued_receipt_job_once_only_on_paid_transition', function () {
    Queue::fake();

    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $plan = $plans['pillowtalkbooks'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Queue Receipt Author', 'queue-receipt');
    $bookOne = createCheckoutTestBook($author, ['title' => 'Confirm Receipt Book']);
    $bookTwo = createCheckoutTestBook($author, ['title' => 'Webhook Receipt Book']);
    $bookThree = createCheckoutTestBook($author, ['title' => 'Failed Receipt Book']);
    $token = $author->createToken('test')->plainTextToken;

    $confirmCheckout = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $bookOne->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertCreated();

    $confirmOrderId = $confirmCheckout->json('data.order.id');
    $confirmOrderToken = $confirmCheckout->json('data.order.public_token');
    $confirmIntentId = $confirmCheckout->json('data.order.stripe_payment_intent_id');
    $gateway->setIntentStatus($confirmIntentId, 'succeeded');

    $webhookOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $bookTwo->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDay(),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_webhook_receipt_'.uniqid('', true),
    ]);

    $failedOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $bookThree->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDay(),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_failed_receipt_'.uniqid('', true),
    ]);

    Queue::assertNothingPushed();

    // 1. First confirm transition dispatches receipt job once
    $this->withToken($token)->postJson("/api/author/orders/{$confirmOrderToken}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', PromotionOrder::STATUS_PAID);

    Queue::assertPushed(SendPromotionConfirmedEmailJob::class, 1);
    Queue::assertPushed(SendPromotionConfirmedEmailJob::class, fn (SendPromotionConfirmedEmailJob $job): bool => $job->orderId === $confirmOrderId);

    // Repeat confirm and duplicate webhook for the same paid order must NOT dispatch again
    $this->withToken($token)->postJson("/api/author/orders/{$confirmOrderToken}/confirm")->assertOk();
    $confirmWebhookPayload = json_encode([
        'id' => 'evt_confirm_dup',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => ['id' => $confirmIntentId, 'status' => 'succeeded']],
    ], JSON_THROW_ON_ERROR);
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $confirmWebhookPayload)->assertOk();

    Queue::assertPushed(SendPromotionConfirmedEmailJob::class, 1);

    // 2. First webhook paid transition for second order dispatches receipt job once
    $webhookPayload = json_encode([
        'id' => 'evt_webhook_receipt_ok',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => ['id' => $webhookOrder->stripe_payment_intent_id, 'status' => 'succeeded']],
    ], JSON_THROW_ON_ERROR);
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $webhookPayload)->assertOk();

    Queue::assertPushed(SendPromotionConfirmedEmailJob::class, 2);
    Queue::assertPushed(SendPromotionConfirmedEmailJob::class, fn (SendPromotionConfirmedEmailJob $job): bool => $job->orderId === $webhookOrder->id);

    // Replay webhook & confirm on second order must not dispatch again
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $webhookPayload)->assertOk();
    $this->withToken($token)->postJson("/api/author/orders/{$webhookOrder->public_token}/confirm")->assertOk();

    Queue::assertPushed(SendPromotionConfirmedEmailJob::class, 2);

    // 3. Failed payment webhook never dispatches receipt job
    $failedPayload = json_encode([
        'id' => 'evt_webhook_receipt_fail',
        'type' => 'payment_intent.payment_failed',
        'data' => ['object' => ['id' => $failedOrder->stripe_payment_intent_id, 'status' => 'requires_payment_method']],
    ], JSON_THROW_ON_ERROR);
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't=123,v1=valid',
    ], $failedPayload)->assertOk();

    Queue::assertPushed(SendPromotionConfirmedEmailJob::class, 2);
});

test('send_promotion_confirmed_email_job_sends_brevo_receipt_and_skips_placeholder_in_testing_but_throws_in_production', function () {
    $plans = ensureFourPromotionPlans();
    $plan = $plans['13-horror-street'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Receipt Recipient', 'receipt-recipient');
    $genres = ensureCheckoutTestGenres();
    $book = createCheckoutTestBook($author, [
        'title' => 'Midnight Meridian',
        'genre_id' => $genres['horror']->id,
    ]);
    $start = CarbonImmutable::today();
    $end = $start->addDay();

    $order = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $start,
        'promotion_ends_at' => $end,
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_receipt_job_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $job = new SendPromotionConfirmedEmailJob($order->id);
    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([10, 60]);

    $mailer = app(BrevoMailerService::class);

    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::sequence()
            ->push(['messageId' => '<receipt-ok>'], 201)
            ->push(['message' => 'Brevo error'], 500),
    ]);

    // 1. Testing environment skips placeholder/blank key cleanly without HTTP calls
    config()->set('services.brevo.api_key', 'test_brevo_key');
    $job->handle($mailer);
    Http::assertNothingSent();

    config()->set('services.brevo.api_key', '');
    $job->handle($mailer);
    Http::assertNothingSent();

    // 2. Production environment throws BrevoDeliveryException when key is blank/missing
    $originalEnv = $this->app['env'];
    $this->app['env'] = 'production';
    try {
        expect(fn () => $job->handle($mailer))->toThrow(BrevoDeliveryException::class);
    } finally {
        $this->app['env'] = $originalEnv;
    }

    // 3. Configured key sends formatted Brevo receipt email
    config()->set('services.brevo.api_key', 'real-test-brevo-key');
    config()->set('mail.from.address', 'receipts@bookboost.test');
    config()->set('mail.from.name', 'BookBoost');

    $job->handle($mailer);

    Http::assertSent(function ($request) use ($author, $book, $plan, $start, $end): bool {
        $payload = $request->data();
        $html = (string) ($payload['htmlContent'] ?? '');
        $text = (string) ($payload['textContent'] ?? '');

        return $request->url() === 'https://api.brevo.com/v3/smtp/email'
            && $request->header('api-key')[0] === 'real-test-brevo-key'
            && ($payload['to'][0]['email'] ?? null) === $author->email
            && ($payload['to'][0]['name'] ?? null) === $author->name
            && str_contains((string) ($payload['subject'] ?? ''), 'Midnight Meridian')
            && str_contains($html, $book->title)
            && str_contains($html, $plan->name)
            && str_contains($html, '$29.00')
            && str_contains($html, $start->toDateString())
            && str_contains($html, $end->toDateString())
            && str_contains($text, $book->title)
            && str_contains($text, '$29.00');
    });

    // 4. Upstream Brevo 500 throws BrevoDeliveryException so queue retries
    expect(fn () => $job->handle($mailer))->toThrow(BrevoDeliveryException::class);
});

test('checkout_rejects_legacy_book_id_only_payload_and_non_token_formats_with_422', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $plan = $plans['pillowtalkbooks'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Legacy Payload Author', 'legacy-checkout');
    $book = createCheckoutTestBook($author, ['status' => Book::STATUS_PUBLISHED]);
    $token = $author->createToken('test')->plainTextToken;
    $today = CarbonImmutable::today()->toDateString();

    // Legacy book_id-only payload without book_token must fail validation with 422 on errors.book_token
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['book_token']])
        ->assertJson(['success' => false, 'data' => null]);

    // Numeric and malformed book_token formats must fail validation with 422 on errors.book_token
    foreach ([(string) $book->id, ['bad'], 'not-24-chars'] as $invalidBookToken) {
        $this->withToken($token)->postJson('/api/author/checkout', [
            'book_token' => $invalidBookToken,
            'plan_id' => $plan->id,
            'promotion_date' => $today,
        ])
            ->assertStatus(422)
            ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['book_token']])
            ->assertJson(['success' => false, 'data' => null]);
    }

    expect(PromotionOrder::where('book_id', $book->id)->count())->toBe(0)
        ->and($gateway->getCreatedIntents())->toHaveCount(0);
});

test('eligibility endpoint returns server_today, plan rules evaluation, and paid-only blocked_windows', function () {
    $plans = ensureFourPromotionPlans();
    $genres = ensureCheckoutTestGenres();
    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Eligibility Author', 'elig-endpoint');
    $otherAuthor = createCheckoutTestUser(User::ROLE_AUTHOR, 'Other Author', 'elig-other');
    $admin = createCheckoutTestUser(User::ROLE_ADMIN, 'Admin User', 'elig-admin');

    $paidRomanceBook = createCheckoutTestBook($author, [
        'title' => 'Paid Romance',
        'genre_id' => $genres['romance']->id,
        'price' => '14.99',
    ]);
    $freeChildrensBook = createCheckoutTestBook($author, [
        'title' => 'Free Kids Story',
        'genre_id' => $genres['childrens']->id,
        'price' => '0.00',
    ]);

    $today = CarbonImmutable::today();
    $paidDate = $today->addDays(10);
    $abandonedDate = $today->addDays(20);

    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $paidRomanceBook->id,
        'plan_id' => $plans['pillowtalkbooks']->id,
        'promotion_date' => $paidDate,
        'promotion_ends_at' => $paidDate->addDay(),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_elig_paid_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $paidRomanceBook->id,
        'plan_id' => $plans['pillowtalkbooks']->id,
        'promotion_date' => $abandonedDate,
        'promotion_ends_at' => $abandonedDate->addDay(),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_elig_pend_'.uniqid('', true),
        'expires_at' => now()->addMinutes(20),
    ]);

    $authorToken = $author->createToken('test')->plainTextToken;
    $otherToken = $otherAuthor->createToken('test')->plainTextToken;
    $adminToken = $admin->createToken('test')->plainTextToken;

    $this->getJson("/api/author/books/{$paidRomanceBook->public_token}/promotion-eligibility")->assertStatus(401);
    $this->withToken($adminToken)->getJson("/api/author/books/{$paidRomanceBook->public_token}/promotion-eligibility")->assertStatus(403);
    $this->withToken($otherToken)->getJson("/api/author/books/{$paidRomanceBook->public_token}/promotion-eligibility")->assertStatus(403);
    $this->withToken($authorToken)->getJson("/api/author/books/{$paidRomanceBook->id}/promotion-eligibility")->assertStatus(404);

    $this->app['auth']->forgetGuards();

    $romanceRes = $this->withToken($authorToken)
        ->getJson("/api/author/books/{$paidRomanceBook->public_token}/promotion-eligibility")
        ->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
            'meta' => null,
        ]);

    expect($romanceRes->json('data.server_today'))->toBe($today->toDateString())
        ->and($romanceRes->json('data.book.public_token'))->toBe($paidRomanceBook->public_token)
        ->and($romanceRes->json('data.book_promotion_block.blocked'))->toBeTrue()
        ->and($romanceRes->json('data.book_promotion_block.status'))->toBe('scheduled')
        ->and($romanceRes->json('data.book_promotion_block.next_eligible_date'))->toBe($paidDate->addDays(30)->toDateString());

    $romancePlans = collect($romanceRes->json('data.plans'))->keyBy('slug');
    expect($romancePlans['pillowtalkbooks']['eligible'])->toBeTrue()
        ->and($romancePlans['pillowtalkbooks']['ineligible_reason'])->toBeNull()
        ->and($romancePlans['13-horror-street']['eligible'])->toBeFalse()
        ->and($romancePlans['13-horror-street']['ineligible_reason'])->toContain('genre')
        ->and($romancePlans['momma-says-read']['eligible'])->toBeFalse()
        ->and($romancePlans['momma-says-read']['ineligible_reason'])->toContain('genre')
        ->and($romancePlans['perma-free']['eligible'])->toBeFalse()
        ->and($romancePlans['perma-free']['ineligible_reason'])->toContain('$0.00');

    $blockedWindows = $romanceRes->json('data.blocked_windows');
    expect($blockedWindows)->toHaveCount(1)
        ->and($blockedWindows[0]['start_date'])->toBe($paidDate->subDays(29)->toDateString())
        ->and($blockedWindows[0]['end_date'])->toBe($paidDate->addDays(29)->toDateString())
        ->and($blockedWindows[0]['source_promotion_date'])->toBe($paidDate->toDateString())
        ->and($blockedWindows[0]['plan_name'])->toBe('Pillowtalkbooks');

    $kidsRes = $this->withToken($authorToken)
        ->getJson("/api/author/books/{$freeChildrensBook->public_token}/promotion-eligibility")
        ->assertOk();

    $kidsPlans = collect($kidsRes->json('data.plans'))->keyBy('slug');
    expect($kidsPlans['pillowtalkbooks']['eligible'])->toBeFalse()
        ->and($kidsPlans['13-horror-street']['eligible'])->toBeFalse()
        ->and($kidsPlans['momma-says-read']['eligible'])->toBeTrue()
        ->and($kidsPlans['momma-says-read']['ineligible_reason'])->toBeNull()
        ->and($kidsPlans['perma-free']['eligible'])->toBeTrue()
        ->and($kidsPlans['perma-free']['ineligible_reason'])->toBeNull()
        ->and($kidsRes->json('data.book_promotion_block'))->toBeNull()
        ->and($kidsRes->json('data.blocked_windows'))->toBe([]);
});

test('checkout enforces genre, free book price, weekdays, strict date format, and cross-package 30 day cooldown', function () {
    $gateway = new FakePaymentGateway;
    $gateway->setDefaultStatus('requires_payment_method');
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $genres = ensureCheckoutTestGenres();
    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Rules Author', 'rules-checkout');
    $token = $author->createToken('test')->plainTextToken;

    $paidRomance = createCheckoutTestBook($author, [
        'genre_id' => $genres['romance']->id,
        'price' => '12.99',
    ]);
    $paidChildrens = createCheckoutTestBook($author, [
        'genre_id' => $genres['childrens']->id,
        'price' => '4.99',
    ]);
    $freeChildrens = createCheckoutTestBook($author, [
        'genre_id' => $genres['childrens']->id,
        'price' => '0.00',
    ]);
    $secondFreeChildrens = createCheckoutTestBook($author, [
        'genre_id' => $genres['childrens']->id,
        'price' => '0.00',
    ]);

    $monday = CarbonImmutable::today()->addDays(40)->next(CarbonImmutable::MONDAY);
    $tuesday = $monday->addDay();
    $wednesday = $monday->addDays(2);

    // 1. Genre mismatch -> 422 on plan_id
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $paidRomance->public_token,
        'plan_id' => $plans['13-horror-street']->id,
        'promotion_date' => $monday->toDateString(),
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['plan_id']]);

    // 2. Non-free book on Perma Free -> 422 on plan_id
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $paidChildrens->public_token,
        'plan_id' => $plans['perma-free']->id,
        'promotion_date' => $tuesday->toDateString(),
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['plan_id']]);

    // 3. Wrong weekday on Momma Says Read (Tuesday instead of Monday) & Perma Free (Wednesday instead of Tuesday)
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $freeChildrens->public_token,
        'plan_id' => $plans['momma-says-read']->id,
        'promotion_date' => $tuesday->toDateString(),
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['promotion_date']]);

    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $freeChildrens->public_token,
        'plan_id' => $plans['perma-free']->id,
        'promotion_date' => $wednesday->toDateString(),
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['promotion_date']]);

    // 4. Invalid calendar dates & malformed timestamps -> 422 on promotion_date
    foreach (['2026-02-30', 'not-a-date', '2026-12-20T00:00:00Z'] as $badDate) {
        $this->withToken($token)->postJson('/api/author/checkout', [
            'book_token' => $paidRomance->public_token,
            'plan_id' => $plans['pillowtalkbooks']->id,
            'promotion_date' => $badDate,
        ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['promotion_date']]);
    }

    // 5. Cross-package 30-day cooldown enforcement (paid Momma Says Read on $monday blocks Perma Free within +/-29 days)
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $freeChildrens->id,
        'plan_id' => $plans['momma-says-read']->id,
        'promotion_date' => $monday,
        'promotion_ends_at' => $monday->addDay(),
        'amount' => '25.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_cooldown_src_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    foreach ([
        $monday->subDays(27), // Tuesday, -27 days
        $tuesday,             // Tuesday, +1 day
        $monday->addDays(29), // Tuesday, +29 days
    ] as $blockedTuesday) {
        $this->withToken($token)->postJson('/api/author/checkout', [
            'book_token' => $freeChildrens->public_token,
            'plan_id' => $plans['perma-free']->id,
            'promotion_date' => $blockedTuesday->toDateString(),
        ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['promotion_date']]);
    }

    // Direct API bypass while scheduled is rejected even for +36 days out, until 30 days have passed
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $freeChildrens->public_token,
        'plan_id' => $plans['perma-free']->id,
        'promotion_date' => $monday->addDays(36)->toDateString(),
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['book_token', 'promotion_date']]);

    // Another book by same author still succeeds immediately on $tuesday
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $secondFreeChildrens->public_token,
        'plan_id' => $plans['perma-free']->id,
        'promotion_date' => $tuesday->toDateString(),
    ])->assertCreated();

    // Once 30+ days have passed since $monday, $freeChildrens becomes eligible again
    try {
        CarbonImmutable::setTestNow($monday->addDays(30));
        $this->withToken($token)->postJson('/api/author/checkout', [
            'book_token' => $freeChildrens->public_token,
            'plan_id' => $plans['perma-free']->id,
            'promotion_date' => $monday->addDays(36)->toDateString(),
        ])->assertCreated();
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('option b checkout supersession cancels prior unpaid pending order and marks it failed', function () {
    $gateway = new FakePaymentGateway;
    $gateway->setDefaultStatus('requires_payment_method');
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Option B Author', 'option-b');
    $book = createCheckoutTestBook($author, ['title' => 'Option B Romance']);
    $token = $author->createToken('test')->plainTextToken;

    $firstDate = CarbonImmutable::today()->addDays(5)->toDateString();
    $secondDate = CarbonImmutable::today()->addDays(8)->toDateString();

    $firstRes = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $book->public_token,
        'plan_id' => $plans['pillowtalkbooks']->id,
        'promotion_date' => $firstDate,
    ])->assertCreated();

    $firstOrderId = $firstRes->json('data.order.id');
    $firstIntentId = $firstRes->json('data.order.stripe_payment_intent_id');

    $secondRes = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $book->public_token,
        'plan_id' => $plans['pillowtalkbooks']->id,
        'promotion_date' => $secondDate,
    ])->assertCreated();

    $secondOrderId = $secondRes->json('data.order.id');
    $secondIntentId = $secondRes->json('data.order.stripe_payment_intent_id');

    expect($secondOrderId)->not->toBe($firstOrderId)
        ->and($secondIntentId)->not->toBe($firstIntentId)
        ->and($gateway->getCancelledIntents())->toContain($firstIntentId)
        ->and($gateway->retrievePaymentIntentStatus($firstIntentId))->toBe('canceled')
        ->and(PromotionOrder::findOrFail($firstOrderId)->status)->toBe(PromotionOrder::STATUS_FAILED)
        ->and(PromotionOrder::findOrFail($secondOrderId)->status)->toBe(PromotionOrder::STATUS_PENDING);
});

test('stripe succeeded race guard promotes pending order to paid on duplicate checkout or cancel', function () {
    Queue::fake();

    $gateway = new FakePaymentGateway;
    $gateway->setDefaultStatus('requires_payment_method');
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Race Guard Author', 'race-guard');
    $bookOne = createCheckoutTestBook($author, ['title' => 'Checkout Race Book']);
    $bookTwo = createCheckoutTestBook($author, ['title' => 'Cancel Race Book']);
    $token = $author->createToken('test')->plainTextToken;

    $today = CarbonImmutable::today();

    // 1. Checkout race: prior pending order already succeeded on Stripe -> promote to paid and reject duplicate checkout (422)
    $firstRes = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $bookOne->public_token,
        'plan_id' => $plans['pillowtalkbooks']->id,
        'promotion_date' => $today->toDateString(),
    ])->assertCreated();

    $firstOrderId = $firstRes->json('data.order.id');
    $firstIntentId = $firstRes->json('data.order.stripe_payment_intent_id');
    $gateway->setIntentStatus($firstIntentId, 'succeeded');

    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $bookOne->public_token,
        'plan_id' => $plans['pillowtalkbooks']->id,
        'promotion_date' => $today->addDays(3)->toDateString(),
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['promotion_date']]);

    $promotedOrderOne = PromotionOrder::findOrFail($firstOrderId);
    expect($promotedOrderOne->status)->toBe(PromotionOrder::STATUS_PAID)
        ->and($promotedOrderOne->paid_at)->not->toBeNull()
        ->and($gateway->getCancelledIntents())->not->toContain($firstIntentId);

    Queue::assertPushed(SendPromotionConfirmedEmailJob::class, 1);

    // 2. Cancel race: pending order already succeeded on Stripe -> promote to paid and return 409 Conflict
    $secondRes = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_token' => $bookTwo->public_token,
        'plan_id' => $plans['pillowtalkbooks']->id,
        'promotion_date' => $today->toDateString(),
    ])->assertCreated();

    $secondOrderId = $secondRes->json('data.order.id');
    $secondOrderToken = $secondRes->json('data.order.public_token');
    $secondIntentId = $secondRes->json('data.order.stripe_payment_intent_id');
    $gateway->setIntentStatus($secondIntentId, 'succeeded');

    $this->withToken($token)->postJson("/api/author/orders/{$secondOrderToken}/cancel")
        ->assertStatus(409)
        ->assertJson([
            'success' => false,
            'data' => null,
        ]);

    $promotedOrderTwo = PromotionOrder::findOrFail($secondOrderId);
    expect($promotedOrderTwo->status)->toBe(PromotionOrder::STATUS_PAID)
        ->and($promotedOrderTwo->paid_at)->not->toBeNull()
        ->and($gateway->getCancelledIntents())->not->toContain($secondIntentId);

    Queue::assertPushed(SendPromotionConfirmedEmailJob::class, 2);
});

test('cancel endpoint marks unpaid pending order failed and rejects paid orders with 409', function () {
    $gateway = new FakePaymentGateway;
    $gateway->setDefaultStatus('requires_payment_method');
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $plans = ensureFourPromotionPlans();
    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Cancel Author', 'cancel-author');
    $otherAuthor = createCheckoutTestUser(User::ROLE_AUTHOR, 'Cancel Intruder', 'cancel-intruder');
    $admin = createCheckoutTestUser(User::ROLE_ADMIN, 'Cancel Admin', 'cancel-admin');

    $bookOne = createCheckoutTestBook($author, ['title' => 'Cancellable Book']);
    $bookTwo = createCheckoutTestBook($author, ['title' => 'Paid Uncancellable Book']);
    $authorToken = $author->createToken('test')->plainTextToken;
    $otherToken = $otherAuthor->createToken('test')->plainTextToken;
    $adminToken = $admin->createToken('test')->plainTextToken;

    $checkoutRes = $this->withToken($authorToken)->postJson('/api/author/checkout', [
        'book_token' => $bookOne->public_token,
        'plan_id' => $plans['pillowtalkbooks']->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertCreated();

    $orderId = $checkoutRes->json('data.order.id');
    $orderToken = $checkoutRes->json('data.order.public_token');
    $intentId = $checkoutRes->json('data.order.stripe_payment_intent_id');

    $this->flushHeaders();
    $this->app['auth']->forgetGuards();
    $this->postJson("/api/author/orders/{$orderToken}/cancel")->assertStatus(401);
    $this->withToken($adminToken)->postJson("/api/author/orders/{$orderToken}/cancel")->assertStatus(403);
    $this->app['auth']->forgetGuards();
    $this->withToken($otherToken)->postJson("/api/author/orders/{$orderToken}/cancel")->assertStatus(403);
    $this->app['auth']->forgetGuards();
    $this->withToken($authorToken)->postJson("/api/author/orders/{$orderId}/cancel")->assertStatus(404);

    $this->app['auth']->forgetGuards();

    $cancelRes = $this->withToken($authorToken)->postJson("/api/author/orders/{$orderToken}/cancel");
    $cancelRes->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'id' => $orderId,
                'public_token' => $orderToken,
                'status' => PromotionOrder::STATUS_FAILED,
            ],
            'error' => null,
        ]);

    expect(PromotionOrder::findOrFail($orderId)->status)->toBe(PromotionOrder::STATUS_FAILED)
        ->and($gateway->getCancelledIntents())->toContain($intentId)
        ->and($gateway->retrievePaymentIntentStatus($intentId))->toBe('canceled');

    $paidOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $bookTwo->id,
        'plan_id' => $plans['pillowtalkbooks']->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDay(),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_already_paid_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $this->withToken($authorToken)->postJson("/api/author/orders/{$paidOrder->public_token}/cancel")
        ->assertStatus(409)
        ->assertJson([
            'success' => false,
            'data' => null,
        ]);

    expect($paidOrder->fresh()->status)->toBe(PromotionOrder::STATUS_PAID);
});
