<?php

use App\Models\Book;
use App\Models\ContactInquiry;
use App\Models\NewsletterSubscriber;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\PublicCatalogCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

function createPublicTestUser(string $role = User::ROLE_AUTHOR, string $name = 'Author Name', string $prefix = 'pub-user'): User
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

function createPublicTestPlan(string $name = 'Weekend Spotlight', int $durationDays = 3, string $price = '49.00'): PromotionPlan
{
    return PromotionPlan::create([
        'name' => $name,
        'slug' => 'plan-'.uniqid('', true),
        'price' => $price,
        'description' => 'Test promotion plan.',
        'duration_days' => $durationDays,
        'active' => true,
    ]);
}

function createPublicTestBook(User $author, array $overrides = []): Book
{
    return Book::create(array_merge([
        'user_id' => $author->id,
        'title' => 'Book '.uniqid('', true),
        'description' => 'A compelling test book description.',
        'cover_image' => null,
        'price' => '14.99',
        'status' => Book::STATUS_PUBLISHED,
    ], $overrides));
}

function createMinimalPngBytes(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
}

test('public_books_ranks_active_paid_promotions_first_and_excludes_future_or_expired_promotions', function () {
    $today = CarbonImmutable::today();
    $author = createPublicTestUser(User::ROLE_AUTHOR, 'Rank Author', 'rank');
    $plan = createPublicTestPlan('Launch Stack', 7, '99.00');

    $unpromotedNewest = createPublicTestBook($author, [
        'title' => 'Unpromoted Newest Book',
        'created_at' => now()->addMinutes(10),
    ]);

    $expiredPromoBook = createPublicTestBook($author, [
        'title' => 'Expired Promo Book',
        'created_at' => now()->subDays(5),
    ]);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $expiredPromoBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->subDays(7),
        'promotion_ends_at' => $today,
        'amount' => '99.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_exp_'.uniqid('', true),
        'paid_at' => now()->subDays(7),
    ]);

    $futurePromoBook = createPublicTestBook($author, [
        'title' => 'Future Promo Book',
        'created_at' => now()->subDays(4),
    ]);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $futurePromoBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->addDay(),
        'promotion_ends_at' => $today->addDays(8),
        'amount' => '99.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_fut_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $pendingPromoBook = createPublicTestBook($author, [
        'title' => 'Pending Promo Book',
        'created_at' => now()->subDays(3),
    ]);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $pendingPromoBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDays(7),
        'amount' => '99.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_pen_'.uniqid('', true),
    ]);

    $activeEarlierBook = createPublicTestBook($author, [
        'title' => 'Active Earlier Promo Book',
        'created_at' => now()->subDays(10),
    ]);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $activeEarlierBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->subDay(),
        'promotion_ends_at' => $today->addDays(6),
        'amount' => '99.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_act1_'.uniqid('', true),
        'paid_at' => now()->subHours(5),
    ]);

    $activeLatestBook = createPublicTestBook($author, [
        'title' => 'Active Latest Promo Book',
        'created_at' => now()->subDays(12),
    ]);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $activeLatestBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDays(7),
        'amount' => '99.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_act2_'.uniqid('', true),
        'paid_at' => now()->subMinutes(10),
    ]);

    $draftPromotedBook = createPublicTestBook($author, [
        'title' => 'Draft Promoted Hidden Book',
        'status' => Book::STATUS_DRAFT,
    ]);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $draftPromotedBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDays(7),
        'amount' => '99.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_draft_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    PublicCatalogCache::forgetCatalog();

    $response = $this->getJson('/api/public/books?search=Promo&per_page=50');

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
        ]);

    $items = collect($response->json('data'));
    $ids = $items->pluck('id')->all();

    expect($ids)->not->toContain($draftPromotedBook->id);

    $posActiveLatest = array_search($activeLatestBook->id, $ids, true);
    $posActiveEarlier = array_search($activeEarlierBook->id, $ids, true);
    $posPending = array_search($pendingPromoBook->id, $ids, true);
    $posFuture = array_search($futurePromoBook->id, $ids, true);
    $posExpired = array_search($expiredPromoBook->id, $ids, true);

    expect($posActiveLatest)->toBe(0)
        ->and($posActiveEarlier)->toBe(1)
        ->and($posPending)->toBeGreaterThan(1)
        ->and($posFuture)->toBeGreaterThan(1)
        ->and($posExpired)->toBeGreaterThan(1);

    $firstItem = $items->firstWhere('id', $activeLatestBook->id);
    $expiredItem = $items->firstWhere('id', $expiredPromoBook->id);
    $futureItem = $items->firstWhere('id', $futurePromoBook->id);

    expect($firstItem['is_featured'])->toBeTrue()
        ->and($firstItem['public_token'])->toBe($activeLatestBook->public_token)
        ->and($firstItem['active_promotion_plan']['name'])->toBe('Launch Stack')
        ->and($firstItem['active_promotion_plan']['duration_days'])->toBe(7)
        ->and($expiredItem['is_featured'])->toBeFalse()
        ->and($expiredItem['active_promotion_plan'])->toBeNull()
        ->and($futureItem['is_featured'])->toBeFalse()
        ->and($futureItem['active_promotion_plan'])->toBeNull();
});

test('public_featured_returns_up_to_four_books_with_fallback_to_latest_published', function () {
    $today = CarbonImmutable::today();
    $author = createPublicTestUser(User::ROLE_AUTHOR, 'Featured Author', 'featured');
    $plan = createPublicTestPlan('Daily Boost', 1, '19.00');

    // Clear existing published books inside this transaction to test pure fallback behavior
    Book::query()->delete();

    $promotedBook = createPublicTestBook($author, [
        'title' => 'Featured Promoted Book',
        'created_at' => now()->subDays(10),
    ]);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $promotedBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDay(),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_feat_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $fallbackBooks = [];
    for ($i = 1; $i <= 5; $i++) {
        $fallbackBooks[] = createPublicTestBook($author, [
            'title' => "Fallback Book {$i}",
            'created_at' => now()->subMinutes(10 - $i),
        ]);
    }

    PublicCatalogCache::forgetCatalog();

    $response = $this->getJson('/api/public/books?featured=1');

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
        ]);

    $data = $response->json('data');

    expect($data)->toHaveCount(4)
        ->and($data[0]['id'])->toBe($promotedBook->id)
        ->and($data[0]['is_featured'])->toBeTrue()
        ->and($data[1]['id'])->toBe($fallbackBooks[4]->id)
        ->and($data[1]['is_featured'])->toBeFalse()
        ->and($data[2]['id'])->toBe($fallbackBooks[3]->id)
        ->and($data[3]['id'])->toBe($fallbackBooks[2]->id);
});

test('draft_book_detail_and_cover_return_404_to_public', function () {
    Storage::fake('local');

    $author = createPublicTestUser(User::ROLE_AUTHOR, 'Draft Owner', 'draft');
    $coverPath = 'covers/draft-cover-'.uniqid('', true).'.png';
    Storage::disk('local')->put($coverPath, createMinimalPngBytes());

    $draftBook = createPublicTestBook($author, [
        'title' => 'Secret Draft Manuscript',
        'cover_image' => $coverPath,
        'status' => Book::STATUS_DRAFT,
    ]);

    $this->getJson("/api/public/books/{$draftBook->public_token}")
        ->assertStatus(404)
        ->assertJson([
            'success' => false,
            'data' => null,
            'error' => 'Book not found.',
            'meta' => null,
        ]);

    $this->get("/api/public/covers/{$draftBook->public_token}")
        ->assertStatus(404);
});

test('newsletter_subscribe_is_idempotent_and_validates_email', function () {
    $this->postJson('/api/public/newsletter', [
        'email' => 'not-an-email',
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['email']]);

    $rawEmail = '  Reader.'.uniqid('', true).'@BookBoost.TEST  ';
    $normalizedEmail = mb_strtolower(trim($rawEmail));

    $firstResponse = $this->postJson('/api/public/newsletter', [
        'email' => $rawEmail,
    ]);

    $firstResponse->assertStatus(201)
        ->assertJson([
            'success' => true,
            'data' => [
                'subscribed' => true,
                'already_subscribed' => false,
                'email' => $normalizedEmail,
            ],
            'error' => null,
        ]);

    expect(NewsletterSubscriber::where('email', $normalizedEmail)->count())->toBe(1);

    $secondResponse = $this->postJson('/api/public/newsletter', [
        'email' => strtoupper($normalizedEmail),
    ]);

    $secondResponse->assertStatus(200)
        ->assertJson([
            'success' => true,
            'data' => [
                'subscribed' => true,
                'already_subscribed' => true,
                'email' => $normalizedEmail,
            ],
            'error' => null,
        ]);

    expect(NewsletterSubscriber::where('email', $normalizedEmail)->count())->toBe(1);
});

test('contact_submission_strips_html_tags_and_saves_pending_inquiry', function () {
    $this->postJson('/api/public/contact', [
        'name' => 'A',
        'email' => 'bad-email',
        'message' => 'short',
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['name', 'email', 'message']]);

    $response = $this->postJson('/api/public/contact', [
        'name' => '<b>Jane</b> <script>alert(1)</script>Reader',
        'email' => '  JANE.READER@Example.COM ',
        'message' => '<p>Hello <strong>BookBoost</strong> team, I have a question about featured books.</p>',
    ]);

    $response->assertStatus(201)
        ->assertJson([
            'success' => true,
            'error' => null,
            'meta' => null,
        ]);

    $inquiryId = $response->json('data.inquiry.id');
    $inquiry = ContactInquiry::find($inquiryId);

    expect($inquiry)->not->toBeNull()
        ->and($inquiry->name)->toBe('Jane alert(1)Reader')
        ->and($inquiry->email)->toBe('jane.reader@example.com')
        ->and($inquiry->message)->toBe('Hello BookBoost team, I have a question about featured books.')
        ->and($inquiry->status)->toBe(ContactInquiry::STATUS_PENDING);
});

test('public_books_supports_search_across_title_description_and_author_and_bounds_per_page_with_no_n_plus_one', function () {
    $author = createPublicTestUser(User::ROLE_AUTHOR, 'Octavia Vance', 'search');

    $matchTitle = createPublicTestBook($author, [
        'title' => 'Quantum Harbor',
        'description' => 'A quiet coastal tale.',
    ]);
    $matchDescription = createPublicTestBook($author, [
        'title' => 'Silver Compass',
        'description' => 'Contains rare astrolabe navigation charts.',
    ]);
    $otherBook = createPublicTestBook($author, [
        'title' => 'Unrelated Volume',
        'description' => 'Nothing matching here.',
    ]);

    PublicCatalogCache::forgetCatalog();

    $this->getJson('/api/public/books?search=Quantum')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $matchTitle->id);

    $this->getJson('/api/public/books?search=astrolabe')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $matchDescription->id);

    $authorRes = $this->getJson('/api/public/books?search=Octavia+Vance&per_page=100');
    $authorRes->assertOk()
        ->assertJsonPath('meta.per_page', 50);

    $returnedIds = collect($authorRes->json('data'))->pluck('id')->all();
    expect($returnedIds)->toContain($matchTitle->id, $matchDescription->id, $otherBook->id);

    PublicCatalogCache::forgetCatalog();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/public/books?per_page=12')->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(count($queries))->toBeLessThanOrEqual(6);
});

test('public_catalog_cache_serves_cached_results_and_invalidates_via_forget_catalog', function () {
    $author = createPublicTestUser(User::ROLE_AUTHOR, 'Cache Author', 'cache');
    $book = createPublicTestBook($author, [
        'title' => 'Cached Catalog Title UniqueToken99',
    ]);

    PublicCatalogCache::forgetCatalog();

    // First call populates cache
    $this->getJson('/api/public/books?search=UniqueToken99')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'Cached Catalog Title UniqueToken99');

    // Mutate DB directly without invalidating cache
    DB::table('books')->where('id', $book->id)->update(['title' => 'Updated Title UniqueToken99']);

    // Second call should hit cache and have 0 DB queries
    DB::flushQueryLog();
    DB::enableQueryLog();
    $cachedResponse = $this->getJson('/api/public/books?search=UniqueToken99');
    $cachedQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $cachedResponse->assertOk()
        ->assertJsonPath('data.0.title', 'Cached Catalog Title UniqueToken99');
    expect($cachedQueries)->toHaveCount(0);

    // Invalidating catalog bumps version and serves fresh DB state
    PublicCatalogCache::forgetCatalog();

    $this->getJson('/api/public/books?search=UniqueToken99')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'Updated Title UniqueToken99');
});

test('published_and_draft_cover_streaming_enforces_auth_headers_and_traversal_guards', function () {
    Storage::fake('local');

    $owner = createPublicTestUser(User::ROLE_AUTHOR, 'Cover Owner', 'cover-owner');
    $otherAuthor = createPublicTestUser(User::ROLE_AUTHOR, 'Other Author', 'cover-other');
    $admin = createPublicTestUser(User::ROLE_ADMIN, 'Admin User', 'cover-admin');

    $publishedPath = 'covers/pub-'.uniqid('', true).'.png';
    $draftPath = 'covers/draft-'.uniqid('', true).'.png';
    Storage::disk('local')->put($publishedPath, createMinimalPngBytes());
    Storage::disk('local')->put($draftPath, createMinimalPngBytes());

    $publishedBook = createPublicTestBook($owner, [
        'cover_image' => $publishedPath,
        'status' => Book::STATUS_PUBLISHED,
    ]);
    $draftBook = createPublicTestBook($owner, [
        'cover_image' => $draftPath,
        'status' => Book::STATUS_DRAFT,
    ]);
    $traversalBook = createPublicTestBook($owner, [
        'cover_image' => 'covers/../../.env',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    // Published cover is accessible publicly with MIME and nosniff headers
    $pubRes = $this->get("/api/public/covers/{$publishedBook->public_token}");
    $pubRes->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // Path traversal is blocked
    $this->get("/api/public/covers/{$traversalBook->public_token}")
        ->assertStatus(404);

    // Another author cannot view draft cover
    $otherToken = $otherAuthor->createToken('test')->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($otherToken)->get("/api/public/covers/{$draftBook->public_token}")
        ->assertStatus(404);

    // Owner can view draft cover
    $ownerToken = $owner->createToken('test')->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($ownerToken)->get("/api/public/covers/{$draftBook->public_token}")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // Admin can view draft cover
    $adminToken = $admin->createToken('test')->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($adminToken)->get("/api/public/covers/{$draftBook->public_token}")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // Published book detail returns clean BookResource shape
    $detailRes = $this->getJson("/api/public/books/{$publishedBook->public_token}");
    $detailRes->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'id' => $publishedBook->id,
                'public_token' => $publishedBook->public_token,
                'title' => $publishedBook->title,
                'description' => $publishedBook->description,
                'price' => '14.99',
                'status' => Book::STATUS_PUBLISHED,
                'cover_url' => "/api/public/covers/{$publishedBook->public_token}",
                'is_featured' => false,
                'active_promotion_plan' => null,
                'author' => [
                    'id' => $owner->id,
                    'name' => $owner->name,
                ],
            ],
            'error' => null,
            'meta' => null,
        ]);
});

test('published_cover_returns_etag_and_cache_control_and_304_on_if_none_match', function () {
    Storage::fake('local');

    $owner = createPublicTestUser(User::ROLE_AUTHOR, 'ETag Author', 'etag-owner');
    $path = 'covers/etag-'.uniqid('', true).'.png';
    Storage::disk('local')->put($path, createMinimalPngBytes());

    $book = createPublicTestBook($owner, [
        'cover_image' => $path,
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $first = $this->get("/api/public/covers/{$book->public_token}");
    $first->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $etag = $first->headers->get('ETag');
    $lastModified = $first->headers->get('Last-Modified');
    $cacheControl = (string) $first->headers->get('Cache-Control');

    expect($etag)->not->toBeNull()
        ->and($etag)->toStartWith('"')
        ->and($etag)->toEndWith('"')
        ->and($lastModified)->not->toBeNull()
        ->and($cacheControl)->toContain('public')
        ->and($cacheControl)->toContain('max-age=86400');

    // Exact ETag match returns 304 with empty body and preserved caching headers
    $exactMatch = $this->withHeaders([
        'If-None-Match' => $etag,
    ])->get("/api/public/covers/{$book->public_token}");

    $exactMatch->assertStatus(304)
        ->assertHeader('ETag', $etag)
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $exactMatch->headers->get('Cache-Control'))->toContain('public')
        ->and((string) $exactMatch->headers->get('Cache-Control'))->toContain('max-age=86400')
        ->and($exactMatch->getContent())->toBe('');

    // Comma-separated ETag list with weak W/ prefix returns 304
    $listMatch = $this->withHeaders([
        'If-None-Match' => '"stale-tag", W/'.$etag.', "another-tag"',
    ])->get("/api/public/covers/{$book->public_token}");

    $listMatch->assertStatus(304)
        ->assertHeader('ETag', $etag)
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $listMatch->headers->get('Cache-Control'))->toContain('public')
        ->and((string) $listMatch->headers->get('Cache-Control'))->toContain('max-age=86400')
        ->and($listMatch->getContent())->toBe('');

    // Wildcard If-None-Match returns 304
    $wildcardMatch = $this->withHeaders([
        'If-None-Match' => '*',
    ])->get("/api/public/covers/{$book->public_token}");

    $wildcardMatch->assertStatus(304)
        ->assertHeader('ETag', $etag)
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($wildcardMatch->getContent())->toBe('');

    // Non-matching If-None-Match ignores If-Modified-Since and returns 200 with content
    $mismatch = $this->withHeaders([
        'If-None-Match' => '"different-etag"',
        'If-Modified-Since' => $lastModified,
    ])->get("/api/public/covers/{$book->public_token}");

    $mismatch->assertOk();
    expect($mismatch->streamedContent())->toBe(createMinimalPngBytes());

    // Matching If-Modified-Since without If-None-Match returns 304
    $this->flushHeaders();
    $modifiedMatch = $this->withHeaders([
        'If-Modified-Since' => $lastModified,
    ])->get("/api/public/covers/{$book->public_token}");

    $modifiedMatch->assertStatus(304)
        ->assertHeader('ETag', $etag)
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $modifiedMatch->headers->get('Cache-Control'))->toContain('public')
        ->and((string) $modifiedMatch->headers->get('Cache-Control'))->toContain('max-age=86400')
        ->and($modifiedMatch->getContent())->toBe('');

    // Older If-Modified-Since returns 200
    $this->flushHeaders();
    $olderDate = $this->withHeaders([
        'If-Modified-Since' => 'Wed, 01 Jan 2020 00:00:00 GMT',
    ])->get("/api/public/covers/{$book->public_token}");

    $olderDate->assertOk();
    expect($olderDate->streamedContent())->toBe(createMinimalPngBytes());
});

test('cover_controller_supports_x_accel_redirect_and_x_sendfile_drivers_while_enforcing_draft_auth', function () {
    Storage::fake('local');

    $owner = createPublicTestUser(User::ROLE_AUTHOR, 'Offload Owner', 'offload-owner');
    $pubRelative = 'sub/pub-'.uniqid('', true).'.png';
    $draftRelative = 'draft-'.uniqid('', true).'.png';
    $pubPath = 'covers/'.$pubRelative;
    $draftPath = 'covers/'.$draftRelative;

    Storage::disk('local')->put($pubPath, createMinimalPngBytes());
    Storage::disk('local')->put($draftPath, createMinimalPngBytes());

    $publishedBook = createPublicTestBook($owner, [
        'cover_image' => $pubPath,
        'status' => Book::STATUS_PUBLISHED,
    ]);
    $draftBook = createPublicTestBook($owner, [
        'cover_image' => $draftPath,
        'status' => Book::STATUS_DRAFT,
    ]);

    $ownerToken = $owner->createToken('test')->plainTextToken;

    // 1. x-accel driver
    config()->set('bookboost.covers.driver', 'x-accel');
    config()->set('bookboost.covers.x_accel_prefix', '/_internal_covers');

    $accelPub = $this->get("/api/public/covers/{$publishedBook->public_token}");
    $accelPub->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Accel-Redirect', '/_internal_covers/'.$pubRelative)
        ->assertHeaderMissing('X-Sendfile');
    expect($accelPub->headers->get('ETag'))->not->toBeNull()
        ->and((string) $accelPub->headers->get('Cache-Control'))->toContain('public')
        ->and((string) $accelPub->headers->get('Cache-Control'))->toContain('max-age=86400')
        ->and($accelPub->getContent())->toBe('');

    app('auth')->forgetGuards();
    $accelUnauthDraft = $this->get("/api/public/covers/{$draftBook->public_token}");
    $accelUnauthDraft->assertStatus(404)
        ->assertHeaderMissing('X-Accel-Redirect')
        ->assertHeaderMissing('X-Sendfile');

    app('auth')->forgetGuards();
    $accelOwnerDraft = $this->withToken($ownerToken)->get("/api/public/covers/{$draftBook->public_token}");
    $accelOwnerDraft->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Accel-Redirect', '/_internal_covers/'.$draftRelative)
        ->assertHeaderMissing('ETag')
        ->assertHeaderMissing('X-Sendfile');
    expect((string) $accelOwnerDraft->headers->get('Cache-Control'))->toContain('private')
        ->and((string) $accelOwnerDraft->headers->get('Cache-Control'))->toContain('no-store')
        ->and($accelOwnerDraft->getContent())->toBe('');

    // 2. x-sendfile driver
    config()->set('bookboost.covers.driver', 'x-sendfile');

    $expectedPubFullPath = realpath(Storage::disk('local')->path($pubPath));
    $expectedDraftFullPath = realpath(Storage::disk('local')->path($draftPath));

    $this->flushHeaders();
    app('auth')->forgetGuards();
    $sendfilePub = $this->get("/api/public/covers/{$publishedBook->public_token}");
    $sendfilePub->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Sendfile', $expectedPubFullPath)
        ->assertHeaderMissing('X-Accel-Redirect');
    expect($sendfilePub->headers->get('ETag'))->not->toBeNull()
        ->and((string) $sendfilePub->headers->get('Cache-Control'))->toContain('public')
        ->and((string) $sendfilePub->headers->get('Cache-Control'))->toContain('max-age=86400')
        ->and($sendfilePub->getContent())->toBe('');

    app('auth')->forgetGuards();
    $sendfileUnauthDraft = $this->get("/api/public/covers/{$draftBook->public_token}");
    $sendfileUnauthDraft->assertStatus(404)
        ->assertHeaderMissing('X-Accel-Redirect')
        ->assertHeaderMissing('X-Sendfile');

    app('auth')->forgetGuards();
    $sendfileOwnerDraft = $this->withToken($ownerToken)->get("/api/public/covers/{$draftBook->public_token}");
    $sendfileOwnerDraft->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Sendfile', $expectedDraftFullPath)
        ->assertHeaderMissing('ETag')
        ->assertHeaderMissing('X-Accel-Redirect');
    expect((string) $sendfileOwnerDraft->headers->get('Cache-Control'))->toContain('private')
        ->and((string) $sendfileOwnerDraft->headers->get('Cache-Control'))->toContain('no-store')
        ->and($sendfileOwnerDraft->getContent())->toBe('');
});

test('public_book_detail_exposes_cover_version_and_streams_additional_cover_formats', function () {
    Storage::fake('local');

    $author = createPublicTestUser(User::ROLE_AUTHOR, 'Cover Stream Author', 'cover-stream');

    $image = imagecreatetruecolor(10, 10);
    ob_start();
    imagegif($image);
    $gifBytes = (string) ob_get_clean();
    imagedestroy($image);

    $gifPath = 'covers/public-'.uniqid('', true).'.gif';
    Storage::disk('local')->put($gifPath, $gifBytes);

    $book = createPublicTestBook($author, [
        'cover_image' => $gifPath,
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $detailRes = $this->getJson("/api/public/books/{$book->public_token}")
        ->assertOk();

    $initialVersion = $detailRes->json('data.cover_version');
    expect($initialVersion)->toBeString()->not->toBe('');

    $this->get("/api/public/covers/{$book->public_token}?v={$initialVersion}")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/gif')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $newPath = 'covers/public-'.uniqid('', true).'.jpg';
    Storage::disk('local')->put($newPath, createMinimalPngBytes());
    $book->update(['cover_image' => $newPath]);

    $updatedDetailRes = $this->getJson("/api/public/books/{$book->public_token}")
        ->assertOk();

    expect($updatedDetailRes->json('data.cover_version'))
        ->toBeString()
        ->not->toBe($initialVersion);
});
