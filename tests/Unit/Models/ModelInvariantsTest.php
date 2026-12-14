<?php

use App\Models\AdminActionLog;
use App\Models\Book;
use App\Models\ContactInquiry;
use App\Models\NewsletterSubscriber;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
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
        ->toContain(['book_id', 'status', 'promotion_ends_at']);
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

    $plans = PromotionPlan::orderBy('duration_days')->get();
    expect($plans)->toHaveCount(4)
        ->and($plans->pluck('name')->all())->toBe([
            'Daily Feature Boost',
            'Weekend Spotlight',
            'Newsletter Takeover',
            'Full Launch Stack',
        ])
        ->and($plans->pluck('price')->map(fn ($p) => (string) $p)->all())->toBe([
            '19.00',
            '49.00',
            '99.00',
            '199.00',
        ])
        ->and($plans->pluck('duration_days')->all())->toBe([1, 3, 7, 14]);

    $books = Book::published()->get();
    expect($books)->toHaveCount(6);

    foreach ($books as $book) {
        expect($book->cover_image)->not->toBeNull()
            ->and(Storage::disk('local')->exists($book->cover_image))->toBeTrue();

        $imageInfo = getimagesizefromstring(Storage::disk('local')->get($book->cover_image));
        expect($imageInfo)->not->toBeFalse()
            ->and($imageInfo['mime'])->toBe('image/png');
    }

    $activeOrders = PromotionOrder::activeOn($today)->get();
    expect($activeOrders)->toHaveCount(2)
        ->and(Book::published()->withActivePromotion($today)->count())->toBe(2);
});
