<?php

use App\Models\AdminActionLog;
use App\Models\Book;
use App\Models\ContactInquiry;
use App\Models\Genre;
use App\Models\NewsletterSubscriber;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

function createUserWithRole(string $role, string $emailPrefix = 'user'): User
{
    $user = new User([
        'name' => ucfirst($role).' User',
        'email' => $emailPrefix.'-'.uniqid('', true).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $user->role = $role;
    $user->save();

    return $user;
}

test('user model does not allow mass assignment of role', function () {
    $user = new User([
        'name' => 'Test',
        'email' => 't@example.com',
        'role' => 'admin',
    ]);

    expect($user->role)->toBeNull();
});

test('user role helpers identify admin and author roles accurately', function () {
    $admin = createUserWithRole('admin', 'admin');
    $author = createUserWithRole('author', 'author');

    expect($admin->isAdmin())->toBeTrue()
        ->and($admin->isAuthor())->toBeFalse()
        ->and($author->isAuthor())->toBeTrue()
        ->and($author->isAdmin())->toBeFalse();
});

test('promotion order activeOn scope matches inclusive start and exclusive end date', function () {
    $today = CarbonImmutable::today();
    $author = createUserWithRole('author', 'promo-author');

    $plan = PromotionPlan::create([
        'name' => 'Test Plan',
        'slug' => 'test-plan-'.uniqid('', true),
        'price' => '49.00',
        'description' => 'Three day spotlight.',
        'duration_days' => 3,
        'active' => true,
    ]);

    $book = Book::create([
        'user_id' => $author->id,
        'title' => 'Scope Test Book',
        'description' => 'A book for testing date boundaries.',
        'price' => '14.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    // Starts today, ends in 3 days => active today
    $activeStartingToday = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDays(3),
        'amount' => '49.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_test_active_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    // Started 3 days ago, ends today => exclusive end date, NOT active today
    $endingToday = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->subDays(3),
        'promotion_ends_at' => $today,
        'amount' => '49.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_test_ending_'.uniqid('', true),
        'paid_at' => now()->subDays(3),
    ]);

    // Starts tomorrow => NOT active today
    $startsTomorrow = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->addDay(),
        'promotion_ends_at' => $today->addDays(4),
        'amount' => '49.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_test_future_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    // Pending today => NOT active today
    $pendingToday = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDays(3),
        'amount' => '49.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_test_pending_'.uniqid('', true),
    ]);

    $activeIds = PromotionOrder::query()
        ->where('book_id', $book->id)
        ->activeOn($today)
        ->pluck('id')
        ->all();

    expect($activeIds)->toContain($activeStartingToday->id)
        ->not->toContain($endingToday->id)
        ->not->toContain($startsTomorrow->id)
        ->not->toContain($pendingToday->id);
});

test('book published scope excludes drafts and active promotion scopes resolve active paid order', function () {
    $today = CarbonImmutable::today();
    $author = createUserWithRole('author', 'book-scope');

    $plan = PromotionPlan::create([
        'name' => 'Daily Boost',
        'slug' => 'daily-boost-'.uniqid('', true),
        'price' => '19.00',
        'description' => 'One day boost.',
        'duration_days' => 1,
        'active' => true,
    ]);

    $publishedPromoted = Book::create([
        'user_id' => $author->id,
        'title' => 'Promoted Published Book',
        'description' => 'Promoted book description.',
        'price' => '12.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $publishedUnpromoted = Book::create([
        'user_id' => $author->id,
        'title' => 'Standard Published Book',
        'description' => 'Standard book description.',
        'price' => '9.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $draftBook = Book::create([
        'user_id' => $author->id,
        'title' => 'Draft Book',
        'description' => 'Draft book description.',
        'price' => '15.00',
        'status' => Book::STATUS_DRAFT,
    ]);

    $paidOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $publishedPromoted->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDay(),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_test_book_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $publishedIds = Book::query()->where('user_id', $author->id)->published()->pluck('id')->all();
    $promotedIds = Book::query()->where('user_id', $author->id)->withActivePromotion($today)->pluck('id')->all();

    expect($publishedIds)->toContain($publishedPromoted->id, $publishedUnpromoted->id)
        ->not->toContain($draftBook->id)
        ->and($promotedIds)->toBe([$publishedPromoted->id])
        ->and($publishedPromoted->fresh()->activePromotionOrder?->id)->toBe($paidOrder->id)
        ->and($publishedUnpromoted->fresh()->activePromotionOrder)->toBeNull();
});

test('contact inquiry protects administrative columns from mass assignment and admin log casts metadata', function () {
    $admin = createUserWithRole('admin', 'log-admin');

    $inquiry = new ContactInquiry([
        'name' => 'Reader Name',
        'email' => 'reader@example.com',
        'message' => 'Hello BookBoost team!',
        'status' => 'replied',
        'replied_by' => $admin->id,
    ]);

    expect($inquiry->status)->toBeNull()
        ->and($inquiry->replied_by)->toBeNull();

    $subscriber = NewsletterSubscriber::create([
        'email' => 'sub-'.uniqid('', true).'@example.com',
        'subscribed_at' => now(),
    ]);
    expect($subscriber->subscribed_at)->not->toBeNull();

    $log = AdminActionLog::create([
        'admin_id' => $admin->id,
        'action' => 'inquiry.replied',
        'target_type' => ContactInquiry::class,
        'target_id' => 1,
        'metadata' => ['recipient' => 'reader@example.com'],
        'ip_address' => '127.0.0.1',
    ]);

    expect($log->fresh()->metadata)->toBe(['recipient' => 'reader@example.com']);
});

test('promotion_orders table defines the required composite indexes', function () {
    $indexes = collect(Schema::getIndexes('promotion_orders'))
        ->pluck('columns')
        ->all();

    expect($indexes)
        ->toContain(['status', 'promotion_date', 'promotion_ends_at'])
        ->toContain(['book_id', 'status', 'promotion_ends_at'])
        ->toContain(['book_id', 'status', 'promotion_date']);
});

test('genre model persists active state, excludes inactive in active scope, and relates to books', function () {
    $author = createUserWithRole('author', 'genre-author');

    $romance = Genre::firstOrCreate(
        ['slug' => 'romance'],
        ['name' => 'Romance', 'active' => true]
    );

    $activeCustom = Genre::create([
        'name' => 'Test Active Genre '.uniqid('', true),
        'slug' => 'test-active-genre-'.uniqid('', true),
        'active' => true,
    ]);

    $inactiveCustom = Genre::create([
        'name' => 'Test Inactive Genre '.uniqid('', true),
        'slug' => 'test-inactive-genre-'.uniqid('', true),
        'active' => false,
    ]);

    $book = Book::create([
        'user_id' => $author->id,
        'genre_id' => $romance->id,
        'title' => 'Genre Bound Book',
        'description' => 'Book bound to Romance genre.',
        'price' => '12.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $activeIds = Genre::active()->pluck('id')->all();

    expect($romance->active)->toBeTrue()
        ->and($inactiveCustom->active)->toBeFalse()
        ->and($activeIds)->toContain($romance->id, $activeCustom->id)
        ->not->toContain($inactiveCustom->id)
        ->and($book->fresh()->genre->id)->toBe($romance->id)
        ->and($romance->books()->pluck('id')->all())->toContain($book->id);
});

test('promotion plan casts rule columns and attaches genres via promotion_plan_genre', function () {
    $romance = Genre::firstOrCreate(
        ['slug' => 'romance'],
        ['name' => 'Romance', 'active' => true]
    );
    $horror = Genre::firstOrCreate(
        ['slug' => 'horror'],
        ['name' => 'Horror', 'active' => true]
    );

    $plan = PromotionPlan::create([
        'name' => 'Rule Cast Plan',
        'slug' => 'rule-cast-plan-'.uniqid('', true),
        'price' => '25.00',
        'description' => 'Plan for testing rule casts and pivot.',
        'duration_days' => 1,
        'active' => true,
        'all_genres' => false,
        'requires_free_book' => true,
        'allowed_weekdays' => [1, 2],
        'cooldown_days' => 30,
    ]);

    $plan->genres()->attach([$romance->id, $horror->id]);

    $freshPlan = $plan->fresh('genres');

    expect($freshPlan->all_genres)->toBeFalse()
        ->and($freshPlan->requires_free_book)->toBeTrue()
        ->and($freshPlan->allowed_weekdays)->toBe([1, 2])
        ->and($freshPlan->cooldown_days)->toBe(30)
        ->and($freshPlan->genres->pluck('id')->all())->toEqualCanonicalizing([$romance->id, $horror->id])
        ->and($romance->promotionPlans()->pluck('promotion_plans.id')->all())->toContain($plan->id);
});

test('promotion order casts expires_at and pendingActive scope filters active pending orders', function () {
    $today = CarbonImmutable::today();
    $author = createUserWithRole('author', 'pending-scope');

    $plan = PromotionPlan::create([
        'name' => 'Pending Scope Plan',
        'slug' => 'pending-scope-plan-'.uniqid('', true),
        'price' => '19.00',
        'description' => 'One day promo.',
        'duration_days' => 1,
        'active' => true,
    ]);

    $book = Book::create([
        'user_id' => $author->id,
        'title' => 'Pending Scope Book',
        'description' => 'Book for pendingActive scope test.',
        'price' => '9.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $nullExpiryPending = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDay(),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'expires_at' => null,
        'stripe_payment_intent_id' => 'pi_pending_null_'.uniqid('', true),
    ]);

    $futureExpiryPending = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->addDays(2),
        'promotion_ends_at' => $today->addDays(3),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'expires_at' => now()->addMinutes(30),
        'stripe_payment_intent_id' => 'pi_pending_future_'.uniqid('', true),
    ]);

    $expiredPending = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->addDays(4),
        'promotion_ends_at' => $today->addDays(5),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'expires_at' => now()->subMinute(),
        'stripe_payment_intent_id' => 'pi_pending_expired_'.uniqid('', true),
    ]);

    $paidOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->addDays(6),
        'promotion_ends_at' => $today->addDays(7),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PAID,
        'expires_at' => now()->addMinutes(30),
        'paid_at' => now(),
        'stripe_payment_intent_id' => 'pi_paid_'.uniqid('', true),
    ]);

    $pendingActiveIds = PromotionOrder::query()
        ->where('book_id', $book->id)
        ->pendingActive()
        ->pluck('id')
        ->all();

    expect($futureExpiryPending->fresh()->expires_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($pendingActiveIds)->toContain($nullExpiryPending->id, $futureExpiryPending->id)
        ->not->toContain($expiredPending->id, $paidOrder->id)
        ->and(config('bookboost.promotions.pending_checkout_ttl_minutes'))->toBe(30);
});

test('database seeder is idempotent and seeds expected accounts, plans, PNG covers, and active promotions', function () {
    app(DatabaseSeeder::class)->run();
    app(DatabaseSeeder::class)->run();

    $today = CarbonImmutable::today();

    $admin = User::where('email', 'admin@bookboost.test')->first();
    $elena = User::where('email', 'elena@bookboost.test')->first();
    $marcus = User::where('email', 'marcus@bookboost.test')->first();

    expect($admin)->not->toBeNull()
        ->and($admin->isAdmin())->toBeTrue()
        ->and(Hash::check('Admin@BookBoost123!', $admin->password))->toBeTrue()
        ->and($elena)->not->toBeNull()
        ->and($elena->isAuthor())->toBeTrue()
        ->and($marcus)->not->toBeNull()
        ->and($marcus->isAuthor())->toBeTrue()
        ->and(User::where('role', User::ROLE_ADMIN)->count())->toBe(1)
        ->and(User::where('role', User::ROLE_AUTHOR)->count())->toBe(2);

    $plans = PromotionPlan::active()->with('genres')->orderBy('id')->get();
    expect($plans)->toHaveCount(4)
        ->and($plans->pluck('name')->all())->toBe([
            'Pillowtalkbooks',
            '13 Horror Street',
            'Momma Says Read',
            'Perma Free',
        ])
        ->and($plans->pluck('price')->map(fn ($p) => (string) $p)->all())->toBe([
            '19.00',
            '29.00',
            '25.00',
            '15.00',
        ])
        ->and($plans->pluck('duration_days')->all())->toBe([1, 1, 1, 1]);

    $plansBySlug = $plans->keyBy('slug');
    expect($plansBySlug['pillowtalkbooks']->all_genres)->toBeFalse()
        ->and($plansBySlug['pillowtalkbooks']->requires_free_book)->toBeFalse()
        ->and($plansBySlug['pillowtalkbooks']->allowed_weekdays)->toBeNull()
        ->and($plansBySlug['pillowtalkbooks']->cooldown_days)->toBe(30)
        ->and($plansBySlug['pillowtalkbooks']->genres->pluck('slug')->all())->toBe(['romance'])
        ->and($plansBySlug['13-horror-street']->genres->pluck('slug')->all())->toBe(['horror'])
        ->and($plansBySlug['momma-says-read']->allowed_weekdays)->toBe([1])
        ->and($plansBySlug['momma-says-read']->genres->pluck('slug')->all())->toBe(['childrens'])
        ->and($plansBySlug['perma-free']->all_genres)->toBeTrue()
        ->and($plansBySlug['perma-free']->requires_free_book)->toBeTrue()
        ->and($plansBySlug['perma-free']->allowed_weekdays)->toBe([2])
        ->and($plansBySlug['perma-free']->genres)->toHaveCount(0);

    $seededGenres = Genre::active()->whereIn('slug', [
        'romance',
        'horror',
        'childrens',
        'fantasy',
        'mystery',
        'thriller',
        'sci-fi',
        'literary-fiction',
        'non-fiction',
    ])->get();
    expect($seededGenres)->toHaveCount(9);

    $books = Book::published()->with('genre')->get();
    expect($books)->toHaveCount(6);

    foreach ($books as $book) {
        expect($book->genre_id)->not->toBeNull()
            ->and($book->genre)->not->toBeNull()
            ->and($book->cover_image)->not->toBeNull()
            ->and(Storage::disk('local')->exists($book->cover_image))->toBeTrue();

        $imageInfo = getimagesizefromstring(Storage::disk('local')->get($book->cover_image));
        expect($imageInfo)->not->toBeFalse()
            ->and($imageInfo['mime'])->toBe('image/png');
    }

    $freeBook = $books->firstWhere('title', 'Notes on Small Harbors');
    expect($freeBook)->not->toBeNull()
        ->and((string) $freeBook->price)->toBe('0.00');

    $activeOrders = PromotionOrder::activeOn($today)->get();
    expect($activeOrders)->toHaveCount(2)
        ->and(Book::published()->withActivePromotion($today)->count())->toBe(2);
});

test('books, promotion_orders, and contact_inquiries auto-generate unique 24-char public_tokens and bind routes to public_token', function () {
    $today = CarbonImmutable::today();
    $author = createUserWithRole('author', 'token-author');

    $plan = PromotionPlan::create([
        'name' => 'Token Test Plan',
        'slug' => 'token-test-plan-'.uniqid('', true),
        'price' => '29.00',
        'description' => 'Token test plan description.',
        'duration_days' => 3,
        'active' => true,
    ]);

    $book1 = Book::create([
        'user_id' => $author->id,
        'title' => 'Token Book One',
        'description' => 'First book for public_token test.',
        'price' => '11.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $book2 = Book::create([
        'user_id' => $author->id,
        'title' => 'Token Book Two',
        'description' => 'Second book for public_token test.',
        'price' => '12.99',
        'status' => Book::STATUS_DRAFT,
    ]);

    $order1 = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book1->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDays(3),
        'amount' => '29.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_token_1_'.uniqid('', true),
    ]);

    $order2 = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book2->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->addDays(4),
        'promotion_ends_at' => $today->addDays(7),
        'amount' => '29.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_token_2_'.uniqid('', true),
    ]);

    $inquiry1 = ContactInquiry::create([
        'name' => 'First Reader',
        'email' => 'reader1@example.com',
        'message' => 'First inquiry message.',
    ]);

    $inquiry2 = ContactInquiry::create([
        'name' => 'Second Reader',
        'email' => 'reader2@example.com',
        'message' => 'Second inquiry message.',
    ]);

    foreach ([$book1, $book2, $order1, $order2, $inquiry1, $inquiry2] as $model) {
        expect($model->public_token)->toMatch('/^[A-Za-z0-9]{24}$/')
            ->and($model->getRouteKeyName())->toBe('public_token');
    }

    expect($book1->public_token)->not->toBe($book2->public_token)
        ->and($order1->public_token)->not->toBe($order2->public_token)
        ->and($inquiry1->public_token)->not->toBe($inquiry2->public_token);

    $spoofedBook = new Book([
        'user_id' => $author->id,
        'title' => 'Spoofed Book',
        'description' => 'Testing mass assignment guard.',
        'price' => '9.99',
        'status' => Book::STATUS_DRAFT,
        'public_token' => 'spoofed-token',
    ]);

    $spoofedOrder = new PromotionOrder([
        'user_id' => $author->id,
        'book_id' => $book1->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDays(3),
        'amount' => '29.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'public_token' => 'spoofed-token',
    ]);

    $spoofedInquiry = new ContactInquiry([
        'name' => 'Spoofer',
        'email' => 'spoof@example.com',
        'message' => 'Trying to spoof token.',
        'public_token' => 'spoofed-token',
    ]);

    expect($spoofedBook->public_token)->toBeNull()
        ->and($spoofedOrder->public_token)->toBeNull()
        ->and($spoofedInquiry->public_token)->toBeNull();

    $spoofedInquiry->save();
    expect($spoofedInquiry->public_token)->toMatch('/^[A-Za-z0-9]{24}$/')
        ->and($spoofedInquiry->public_token)->not->toBe('spoofed-token');

    foreach (['books', 'promotion_orders', 'contact_inquiries'] as $table) {
        $hasUniquePublicTokenIndex = collect(Schema::getIndexes($table))
            ->contains(fn (array $index): bool => $index['columns'] === ['public_token'] && ($index['unique'] ?? false) === true);

        expect($hasUniquePublicTokenIndex)->toBeTrue();
    }
});
