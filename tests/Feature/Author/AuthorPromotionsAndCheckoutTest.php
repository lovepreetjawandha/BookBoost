<?php

use App\Models\Book;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\Contracts\PaymentGatewayInterface;
use App\Services\PublicCatalogCache;
use App\Services\StripePaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

function createCheckoutTestBook(User $author, array $overrides = []): Book
{
    return Book::create(array_merge([
        'user_id' => $author->id,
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
    $definitions = [
        [
            'name' => 'Daily Feature Boost',
            'slug' => 'daily-feature-boost',
            'price' => '19.00',
            'duration_days' => 1,
            'description' => 'Highlighted placement in the daily reader digest and homepage featured row.',
            'active' => true,
        ],
        [
            'name' => 'Weekend Spotlight',
            'slug' => 'weekend-spotlight',
            'price' => '49.00',
            'duration_days' => 3,
            'description' => 'Three-day homepage spotlight plus priority placement on the Books directory.',
            'active' => true,
        ],
        [
            'name' => 'Newsletter Takeover',
            'slug' => 'newsletter-takeover',
            'price' => '99.00',
            'duration_days' => 7,
            'description' => 'Dedicated header slot in the subscriber newsletter and 7-day featured badge.',
            'active' => true,
        ],
        [
            'name' => 'Full Launch Stack',
            'slug' => 'full-launch-stack',
            'price' => '199.00',
            'duration_days' => 14,
            'description' => 'Fourteen-day multi-channel showcase across homepage, catalog spotlight, and newsletter.',
            'active' => true,
        ],
    ];

    $plans = [];
    foreach ($definitions as $planData) {
        $plans[$planData['slug']] = PromotionPlan::updateOrCreate(
            ['slug' => $planData['slug']],
            $planData
        );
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
    $book = createCheckoutTestBook($author, ['title' => 'Harbor Lights']);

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
            'daily-feature-boost',
            'weekend-spotlight',
            'newsletter-takeover',
            'full-launch-stack'
        );

    $weekendPlan = $plans['weekend-spotlight'];
    $today = CarbonImmutable::today();

    // Initiate checkout
    $checkoutResponse = $this->withToken($authorToken)->postJson('/api/author/checkout', [
        'book_id' => $book->id,
        'plan_id' => $weekendPlan->id,
        'promotion_date' => $today->toDateString(),
    ]);

    $checkoutResponse->assertCreated()
        ->assertJson([
            'success' => true,
            'data' => [
                'order' => [
                    'book_id' => $book->id,
                    'plan_id' => $weekendPlan->id,
                    'promotion_date' => $today->toDateString(),
                    'promotion_ends_at' => $today->addDays(3)->toDateString(),
                    'amount' => '49.00',
                    'status' => PromotionOrder::STATUS_PENDING,
                ],
                'publishable_key' => 'pk_fake_bookboost_123',
            ],
            'error' => null,
            'meta' => null,
        ]);

    $orderId = $checkoutResponse->json('data.order.id');
    $intentId = $checkoutResponse->json('data.order.stripe_payment_intent_id');
    $clientSecret = $checkoutResponse->json('data.client_secret');

    expect($orderId)->toBeInt()
        ->and($intentId)->toStartWith('pi_fake_')
        ->and($clientSecret)->toContain($intentId);

    $createdIntents = $gateway->getCreatedIntents();
    expect($createdIntents)->toHaveCount(1)
        ->and($createdIntents[0]['amount_cents'])->toBe(4900)
        ->and($createdIntents[0]['currency'])->toBe('usd')
        ->and($createdIntents[0]['metadata']['order_id'])->toBe((string) $orderId)
        ->and($createdIntents[0]['metadata']['book_id'])->toBe((string) $book->id)
        ->and($createdIntents[0]['metadata']['plan_id'])->toBe((string) $weekendPlan->id)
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
                    'promotion_date',
                    'promotion_ends_at',
                    'amount',
                    'status',
                    'book' => ['id', 'title'],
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
    $launchPlan = $plans['full-launch-stack'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Tamper Tester', 'tamper');
    $token = $author->createToken('test')->plainTextToken;

    $publishedBook = createCheckoutTestBook($author, ['status' => Book::STATUS_PUBLISHED]);
    $draftBook = createCheckoutTestBook($author, ['status' => Book::STATUS_DRAFT]);
    $inactivePlan = PromotionPlan::create([
        'name' => 'Retired Plan',
        'slug' => 'retired-plan-'.uniqid('', true),
        'price' => '29.00',
        'description' => 'Inactive plan for testing.',
        'duration_days' => 2,
        'active' => false,
    ]);

    $today = CarbonImmutable::today()->toDateString();

    // Tampered client amount is ignored; server derives $199.00 (19900 cents)
    $response = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_id' => $publishedBook->id,
        'plan_id' => $launchPlan->id,
        'promotion_date' => $today,
        'amount' => '0.01',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.order.amount', '199.00');

    $orderId = $response->json('data.order.id');
    expect((string) PromotionOrder::findOrFail($orderId)->amount)->toBe('199.00')
        ->and($gateway->getCreatedIntents()[0]['amount_cents'])->toBe(19900);

    // Draft book is blocked with 422
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_id' => $draftBook->id,
        'plan_id' => $launchPlan->id,
        'promotion_date' => $today,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['book_id']])
        ->assertJson(['success' => false]);

    expect(PromotionOrder::where('book_id', $draftBook->id)->count())->toBe(0);

    // Inactive plan is blocked with 422
    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_id' => $publishedBook->id,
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
    $plan = $plans['daily-feature-boost'];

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
        'book_id' => $ownersBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])
        ->assertStatus(403)
        ->assertJson(['success' => false, 'data' => null]);

    $this->withToken($intruderToken)->postJson("/api/author/orders/{$ownersOrder->id}/confirm")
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
    $plan = $plans['daily-feature-boost'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Date Tester', 'past-date');
    $book = createCheckoutTestBook($author);
    $token = $author->createToken('test')->plainTextToken;

    $this->withToken($token)->postJson('/api/author/checkout', [
        'book_id' => $book->id,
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
    $plan = $plans['weekend-spotlight'];

    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Confirm Author', 'confirm-flow');
    $book = createCheckoutTestBook($author, ['title' => 'Promoted After Confirm']);
    $token = $author->createToken('test')->plainTextToken;

    $checkoutResponse = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertCreated();

    $orderId = $checkoutResponse->json('data.order.id');
    $intentId = $checkoutResponse->json('data.order.stripe_payment_intent_id');

    // Non-succeeded PaymentIntent must not mark order paid
    $gateway->setIntentStatus($intentId, 'requires_payment_method');

    $this->withToken($token)->postJson("/api/author/orders/{$orderId}/confirm")
        ->assertStatus(422)
        ->assertJson(['success' => false, 'data' => null]);

    $pendingOrder = PromotionOrder::findOrFail($orderId);
    expect($pendingOrder->status)->toBe(PromotionOrder::STATUS_PENDING)
        ->and($pendingOrder->paid_at)->toBeNull();

    // Succeeded PaymentIntent transitions order to paid and invalidates catalog cache
    $gateway->setIntentStatus($intentId, 'succeeded');
    $versionBeforeConfirm = PublicCatalogCache::version();

    $confirmOne = $this->withToken($token)->postJson("/api/author/orders/{$orderId}/confirm");
    $confirmOne->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'id' => $orderId,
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
    $confirmTwo = $this->withToken($token)->postJson("/api/author/orders/{$orderId}/confirm");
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
    $plan = $plans['daily-feature-boost'];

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
    $plan = $plans['daily-feature-boost'];
    $author = createCheckoutTestUser(User::ROLE_AUTHOR, 'Lock Order Author', 'lock-order');
    $book = createCheckoutTestBook($author, ['title' => 'Lock-Free Gateway Book']);
    $token = $author->createToken('test')->plainTextToken;

    $checkoutResponse = $this->withToken($token)->postJson('/api/author/checkout', [
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertCreated();

    $orderId = $checkoutResponse->json('data.order.id');
    $intentId = $checkoutResponse->json('data.order.stripe_payment_intent_id');
    $spyGateway->setIntentStatus($intentId, 'succeeded');

    $this->withToken($token)->postJson("/api/author/orders/{$orderId}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', PromotionOrder::STATUS_PAID);

    expect($gatewayCalls)->toHaveCount(1)
        ->and($gatewayCalls[0]['intent_id'])->toBe($intentId)
        ->and($gatewayCalls[0]['tx_level'])->toBe($baselineTransactionLevel);

    // Subsequent confirm when order is already paid short-circuits before calling gateway
    $this->withToken($token)->postJson("/api/author/orders/{$orderId}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', PromotionOrder::STATUS_PAID);

    expect($gatewayCalls)->toHaveCount(1);
});
