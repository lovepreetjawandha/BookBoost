<?php

use App\Models\Book;
use App\Models\ContactInquiry;
use App\Models\Genre;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\Contracts\PaymentGatewayInterface;
use App\Services\PublicCatalogCache;
use App\Services\StripePaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakePaymentGateway;

function createPentestUser(string $role = User::ROLE_AUTHOR, string $name = 'Pentest User', string $prefix = 'pentest'): User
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

function createPentestBook(User $author, array $overrides = []): Book
{
    $genreId = $overrides['genre_id'] ?? Genre::updateOrCreate(
        ['slug' => 'romance'],
        ['name' => 'Romance', 'active' => true]
    )->id;

    return Book::create(array_merge([
        'user_id' => $author->id,
        'genre_id' => $genreId,
        'title' => 'Pentest Book '.uniqid('', true),
        'description' => 'A legitimate book description used for security verification.',
        'cover_image' => null,
        'price' => '14.99',
        'status' => Book::STATUS_PUBLISHED,
    ], $overrides));
}

function createPentestPlan(): PromotionPlan
{
    return PromotionPlan::create([
        'name' => 'Pentest Spotlight',
        'slug' => 'pentest-plan-'.uniqid('', true),
        'price' => '49.00',
        'description' => 'Security test promotion plan.',
        'duration_days' => 3,
        'active' => true,
    ]);
}

function pentestMinimalPngBytes(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
}

test('idor matrix blocks guest, admin, and cross-author access across author and admin routes', function () {
    config()->set('services.brevo.api_key', 'fake-brevo-pentest-key');
    config()->set('mail.from.address', 'noreply@bookboost.test');
    config()->set('mail.from.name', 'BookBoost');
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<pentest@brevo>'], 201),
    ]);

    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $owner = createPentestUser(User::ROLE_AUTHOR, 'Owner Author', 'idor-owner');
    $intruder = createPentestUser(User::ROLE_AUTHOR, 'Intruder Author', 'idor-intruder');
    $admin = createPentestUser(User::ROLE_ADMIN, 'Platform Admin', 'idor-admin');

    $ownerBook = createPentestBook($owner, ['title' => 'Owner Confidential Book']);
    $plan = createPentestPlan();
    $ownerOrder = PromotionOrder::create([
        'user_id' => $owner->id,
        'book_id' => $ownerBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDays(3),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_idor_'.uniqid('', true),
    ]);

    $inquiry = new ContactInquiry([
        'name' => 'Reader Inquiry',
        'email' => 'reader-'.uniqid('', true).'@bookboost.test',
        'message' => 'Can you tell me more about upcoming featured books?',
    ]);
    $inquiry->status = ContactInquiry::STATUS_PENDING;
    $inquiry->save();

    $intruderToken = $intruder->createToken('test')->plainTextToken;
    $adminToken = $admin->createToken('test')->plainTextToken;

    // 1. Unauthenticated guest -> 401 across all protected author and admin routes
    $this->getJson('/api/author/books')->assertStatus(401);
    $this->postJson('/api/author/books', [])->assertStatus(401);
    $this->getJson("/api/author/books/{$ownerBook->public_token}")->assertStatus(401);
    $this->putJson("/api/author/books/{$ownerBook->public_token}", [])->assertStatus(401);
    $this->deleteJson("/api/author/books/{$ownerBook->public_token}")->assertStatus(401);
    $this->postJson('/api/author/checkout', [])->assertStatus(401);
    $this->postJson("/api/author/orders/{$ownerOrder->public_token}/confirm")->assertStatus(401);

    $this->getJson('/api/admin/authors')->assertStatus(401);
    $this->getJson('/api/admin/orders')->assertStatus(401);
    $this->getJson('/api/admin/inquiries')->assertStatus(401);
    $this->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", ['reply_message' => 'Unauthorized reply attempt.'])->assertStatus(401);
    $this->getJson('/api/admin/subscribers')->assertStatus(401);

    // 2. Cross-author IDOR -> 403 and no state mutation
    $this->app['auth']->forgetGuards();
    $intruderBooks = $this->withToken($intruderToken)->getJson('/api/author/books')->assertOk();
    expect(collect($intruderBooks->json('data'))->pluck('id')->all())->not->toContain($ownerBook->id);

    $this->withToken($intruderToken)->getJson("/api/author/books/{$ownerBook->public_token}")->assertStatus(403);
    $this->withToken($intruderToken)->putJson("/api/author/books/{$ownerBook->public_token}", [
        'title' => 'Tampered Title',
        'description' => 'Tampered book description from another author.',
        'price' => '1.00',
    ])->assertStatus(403);
    $this->withToken($intruderToken)->deleteJson("/api/author/books/{$ownerBook->public_token}")->assertStatus(403);

    $this->withToken($intruderToken)->postJson('/api/author/checkout', [
        'book_token' => $ownerBook->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertStatus(403);

    $this->withToken($intruderToken)->postJson("/api/author/orders/{$ownerOrder->public_token}/confirm")->assertStatus(403);

    // Intruder blocked from all 5 admin endpoints -> 403
    $this->withToken($intruderToken)->getJson('/api/admin/authors')->assertStatus(403);
    $this->withToken($intruderToken)->getJson('/api/admin/orders')->assertStatus(403);
    $this->withToken($intruderToken)->getJson('/api/admin/inquiries')->assertStatus(403);
    $this->withToken($intruderToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => 'Author attempting admin reply.',
    ])->assertStatus(403);
    $this->withToken($intruderToken)->getJson('/api/admin/subscribers')->assertStatus(403);

    expect($ownerBook->fresh()->title)->toBe('Owner Confidential Book')
        ->and($ownerOrder->fresh()->status)->toBe(PromotionOrder::STATUS_PENDING)
        ->and($gateway->getCreatedIntents())->toHaveCount(0);

    // 3. Admin blocked from author-scoped routes -> 403, allowed on all 5 admin endpoints -> 200
    $this->app['auth']->forgetGuards();
    $this->withToken($adminToken)->getJson('/api/author/books')->assertStatus(403);
    $this->withToken($adminToken)->postJson('/api/author/books', [
        'title' => 'Admin Book Attempt',
        'description' => 'Admin should not create author books.',
        'price' => '10.00',
    ])->assertStatus(403);
    $this->withToken($adminToken)->getJson("/api/author/books/{$ownerBook->public_token}")->assertStatus(403);
    $this->withToken($adminToken)->putJson("/api/author/books/{$ownerBook->public_token}", [
        'title' => 'Admin Edit Attempt',
        'description' => 'Admin should not edit author books.',
        'price' => '10.00',
    ])->assertStatus(403);
    $this->withToken($adminToken)->deleteJson("/api/author/books/{$ownerBook->public_token}")->assertStatus(403);
    $this->withToken($adminToken)->postJson('/api/author/checkout', [
        'book_token' => $ownerBook->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertStatus(403);
    $this->withToken($adminToken)->postJson("/api/author/orders/{$ownerOrder->public_token}/confirm")->assertStatus(403);

    $this->withToken($adminToken)->getJson('/api/admin/authors')->assertOk();
    $this->withToken($adminToken)->getJson('/api/admin/orders')->assertOk();
    $this->withToken($adminToken)->getJson('/api/admin/inquiries')->assertOk();
    $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => 'Thank you for reaching out to BookBoost support.',
    ])->assertOk();
    $this->withToken($adminToken)->getJson('/api/admin/subscribers')->assertOk();
});

test('mass assignment cannot escalate role during registration or reassign book ownership', function () {
    $email = 'escalate-'.uniqid('', true).'@bookboost.test';

    $registerRes = $this->postJson('/api/auth/register', [
        'name' => 'Mallory Escalator',
        'email' => $email,
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'role' => User::ROLE_ADMIN,
        'is_admin' => true,
    ]);

    $registerRes->assertCreated()
        ->assertJsonPath('data.user.role', User::ROLE_AUTHOR);

    $mallory = User::where('email', $email)->firstOrFail();
    $malloryToken = $registerRes->json('data.token');

    expect($mallory->role)->toBe(User::ROLE_AUTHOR);

    $this->app['auth']->forgetGuards();
    $this->withToken($malloryToken)->getJson('/api/admin/authors')->assertStatus(403);

    // Attempt to create and update a book with another author's user_id
    $victim = createPentestUser(User::ROLE_AUTHOR, 'Victim Author', 'victim');
    $genre = Genre::updateOrCreate(['slug' => 'romance'], ['name' => 'Romance', 'active' => true]);

    $createRes = $this->withToken($malloryToken)->postJson('/api/author/books', [
        'user_id' => $victim->id,
        'id' => 999999,
        'genre_id' => $genre->id,
        'title' => 'Ownership Spoof Attempt',
        'description' => 'Trying to assign this book to another author account.',
        'price' => '15.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $createRes->assertCreated();
    $createdBookId = $createRes->json('data.id');
    $createdBookToken = $createRes->json('data.public_token');
    $createdBook = Book::findOrFail($createdBookId);

    expect($createdBookId)->not->toBe(999999)
        ->and($createdBookToken)->toBe($createdBook->public_token)
        ->and($createdBook->user_id)->toBe($mallory->id)
        ->and($createdBook->user_id)->not->toBe($victim->id);

    $this->withToken($malloryToken)->putJson("/api/author/books/{$createdBookToken}", [
        'user_id' => $victim->id,
        'genre_id' => $genre->id,
        'title' => 'Updated Ownership Spoof Attempt',
        'description' => 'Trying to transfer book ownership during update.',
        'price' => '18.00',
    ])->assertOk();

    expect($createdBook->fresh()->user_id)->toBe($mallory->id);
});

test('stored xss payloads are stripped across contact, book, and admin reply inputs', function () {
    config()->set('services.brevo.api_key', 'fake-brevo-pentest-xss');
    config()->set('mail.from.address', 'noreply@bookboost.test');
    config()->set('mail.from.name', 'BookBoost');
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<xss@brevo>'], 201),
    ]);

    // 1. Contact inquiry strips script/img/html tags
    $contactRes = $this->postJson('/api/public/contact', [
        'name' => '<script>alert(1)</script>Alice <img src=x onerror=alert(1)>',
        'email' => 'alice.xss@bookboost.test',
        'message' => '<svg onload=alert(1)>Hello team, please review <script>document.cookie</script>this inquiry.',
    ]);

    $contactRes->assertCreated();
    $inquiry = ContactInquiry::findOrFail($contactRes->json('data.inquiry.id'));

    expect($inquiry->name)->not->toContain('<script>')
        ->and($inquiry->name)->not->toContain('<img')
        ->and($inquiry->name)->toBe('alert(1)Alice')
        ->and($inquiry->message)->not->toContain('<svg')
        ->and($inquiry->message)->not->toContain('<script>');

    // Pure HTML tag payload leaves empty/short string and is rejected with 422
    $this->postJson('/api/public/contact', [
        'name' => '<script></script>',
        'email' => 'empty-xss@bookboost.test',
        'message' => '<iframe src="javascript:alert(1)"></iframe>',
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['name', 'message']]);

    // 2. Book create & update strip XSS tags and serve sanitized content publicly
    $author = createPentestUser(User::ROLE_AUTHOR, 'XSS Author', 'xss-author');
    $authorToken = $author->createToken('test')->plainTextToken;
    $genre = Genre::updateOrCreate(['slug' => 'romance'], ['name' => 'Romance', 'active' => true]);

    $bookRes = $this->withToken($authorToken)->postJson('/api/author/books', [
        'title' => '<script>alert(1)</script>Clean <b>Title</b>',
        'description' => '<img src=x onerror=alert(1)>A thrilling story with <script>evil()</script>clean prose.',
        'genre_id' => $genre->id,
        'price' => '12.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $bookRes->assertCreated();
    $bookId = $bookRes->json('data.id');
    $bookToken = $bookRes->json('data.public_token');
    $book = Book::findOrFail($bookId);

    expect($book->title)->toBe('alert(1)Clean Title')
        ->and($book->title)->not->toContain('<script>')
        ->and($book->description)->not->toContain('<img')
        ->and($book->description)->not->toContain('<script>');

    $this->withToken($authorToken)->putJson("/api/author/books/{$bookToken}", [
        'title' => '<svg/onload=alert(1)>Revised Clean Title',
        'description' => '<script>fetch("//evil.test")</script>Updated clean description with sufficient length.',
        'genre_id' => $genre->id,
        'price' => '15.00',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertOk();

    $publicBookRes = $this->getJson("/api/public/books/{$bookToken}")->assertOk();
    expect($publicBookRes->json('data.title'))->toBe('Revised Clean Title')
        ->and($publicBookRes->json('data.description'))->not->toContain('<script>');

    // 3. Admin reply strips tags and escapes HTML in email body
    $admin = createPentestUser(User::ROLE_ADMIN, 'XSS Admin', 'xss-admin');
    $adminToken = $admin->createToken('test')->plainTextToken;

    $this->app['auth']->forgetGuards();
    $replyRes = $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => '<script>alert(1)</script>Thank you for writing to us today.',
    ]);

    $replyRes->assertOk();
    expect($inquiry->fresh()->reply_message)->toBe('alert(1)Thank you for writing to us today.')
        ->and($inquiry->fresh()->reply_message)->not->toContain('<script>');
});

test('sqli fuzz payloads and malformed search parameters are safely handled on public books search', function () {
    $author = createPentestUser(User::ROLE_AUTHOR, 'SQLi Author', 'sqli');
    $published = createPentestBook($author, [
        'title' => 'Parameterized Queries Handbook',
        'status' => Book::STATUS_PUBLISHED,
    ]);
    $utf8Book = createPentestBook($author, [
        'title' => 'Café Crème & 日本語文学',
        'status' => Book::STATUS_PUBLISHED,
    ]);
    $draft = createPentestBook($author, [
        'title' => 'Secret Unpublished Draft',
        'status' => Book::STATUS_DRAFT,
    ]);

    $initialBookCount = Book::count();

    $payloads = [
        "' OR '1'='1",
        '"; DROP TABLE books;--',
        "%' UNION SELECT 1,2,3,4,5,6,7,8--",
        "1' AND SLEEP(5)--",
        "\\'; EXEC xp_cmdshell('dir');--",
        '%',
        '_',
    ];

    foreach ($payloads as $payload) {
        PublicCatalogCache::forgetCatalog();

        $res = $this->getJson('/api/public/books?search='.urlencode($payload));
        $res->assertOk()
            ->assertJson([
                'success' => true,
                'error' => null,
            ]);

        $ids = collect($res->json('data'))->pluck('id')->all();
        expect($ids)->not->toContain($draft->id);

        if ($payload !== '%' && $payload !== '_') {
            expect($ids)->not->toContain($published->id);
        }
    }

    // Malformed array query param must not trigger a 500 Array to string conversion
    PublicCatalogCache::forgetCatalog();
    $this->getJson('/api/public/books?search[]=foo&per_page[]=bar&page[]=baz')
        ->assertOk()
        ->assertJson(['success' => true, 'error' => null]);

    // Valid multibyte UTF-8 queries (accented & CJK) match cleanly
    foreach (['Café Crème', '日本語文学'] as $utf8Query) {
        PublicCatalogCache::forgetCatalog();
        $utf8Res = $this->getJson('/api/public/books?search='.urlencode($utf8Query));
        $utf8Res->assertOk()
            ->assertJson(['success' => true, 'error' => null]);
        expect(collect($utf8Res->json('data'))->pluck('id')->all())->toContain($utf8Book->id);
    }

    // Malformed / invalid UTF-8 byte sequences must not trigger a 500 JsonException or charset error
    foreach (['%FF%FE', '%C3%28', 'Café%FF%FE'] as $badUtf8Query) {
        PublicCatalogCache::forgetCatalog();
        $this->getJson('/api/public/books?search='.$badUtf8Query)
            ->assertOk()
            ->assertJson(['success' => true, 'error' => null]);
    }

    expect(Book::count())->toBe($initialBookCount);
});

test('spoofed and oversized cover image uploads are rejected without storing files', function () {
    Storage::fake('local');

    $author = createPentestUser(User::ROLE_AUTHOR, 'Upload Pentester', 'upload-pentest');
    $token = $author->createToken('test')->plainTextToken;
    $genre = Genre::updateOrCreate(['slug' => 'romance'], ['name' => 'Romance', 'active' => true]);

    $spoofedUploads = [
        UploadedFile::fake()->createWithContent('shell.jpg', '<?php system($_GET["cmd"]); ?>'),
        UploadedFile::fake()->createWithContent('text-as-png.png', 'not actually a png image payload'),
        UploadedFile::fake()->createWithContent('polyglot.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF<?php phpinfo(); ?>"),
        UploadedFile::fake()->image('oversized.png', 100, 100)->size(2049),
    ];

    foreach ($spoofedUploads as $index => $file) {
        $this->withToken($token)->post('/api/author/books', [
            'title' => "Upload Rejection Test {$index}",
            'description' => 'Valid description to isolate file validation rules.',
            'genre_id' => $genre->id,
            'price' => '19.99',
            'cover_image' => $file,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['cover_image']])
            ->assertJson(['success' => false]);
    }

    expect(Storage::disk('local')->allFiles('covers'))->toBeEmpty();
});

test('tampered stripe webhook signatures and malformed payloads are rejected with 400', function () {
    $author = createPentestUser(User::ROLE_AUTHOR, 'Webhook Pentester', 'webhook-pentest');
    $book = createPentestBook($author);
    $plan = createPentestPlan();

    $order = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDays(3),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_tamper_'.uniqid('', true),
    ]);

    $payload = json_encode([
        'id' => 'evt_tamper_1',
        'type' => 'payment_intent.succeeded',
        'data' => [
            'object' => [
                'id' => $order->stripe_payment_intent_id,
                'status' => 'succeeded',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    // Test against real StripePaymentService HMAC verification
    config()->set('services.stripe.webhook_secret', 'fake-stripe-pentest-secret');
    $this->app->instance(PaymentGatewayInterface::class, new StripePaymentService);

    // 1. Missing Stripe-Signature header
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $payload)->assertStatus(400)
        ->assertJson(['success' => false, 'data' => null]);

    // 2. Invalid HMAC signature
    $timestamp = time();
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1=".str_repeat('0', 64),
    ], $payload)->assertStatus(400)
        ->assertJson(['success' => false, 'data' => null]);

    // 3. Valid HMAC computed for different payload (body tampering)
    $forgedSignature = hash_hmac('sha256', "{$timestamp}.{\"tampered\":true}", 'fake-stripe-pentest-secret');
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$forgedSignature}",
    ], $payload)->assertStatus(400)
        ->assertJson(['success' => false, 'data' => null]);

    // 4. Malformed JSON with valid HMAC signature
    $malformedBody = '{not-valid-json';
    $malformedSig = hash_hmac('sha256', "{$timestamp}.{$malformedBody}", 'fake-stripe-pentest-secret');
    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$malformedSig}",
    ], $malformedBody)->assertStatus(400)
        ->assertJson(['success' => false, 'data' => null]);

    expect($order->fresh()->status)->toBe(PromotionOrder::STATUS_PENDING);
});

test('private bucket draft covers are isolated from guests and other authors and reject traversal paths', function () {
    Storage::fake('local');

    $owner = createPentestUser(User::ROLE_AUTHOR, 'Cover Owner', 'cov-owner');
    $otherAuthor = createPentestUser(User::ROLE_AUTHOR, 'Other Author', 'cov-other');
    $admin = createPentestUser(User::ROLE_ADMIN, 'Admin Viewer', 'cov-admin');

    $draftPath = 'covers/draft-secret-'.uniqid('', true).'.png';
    Storage::disk('local')->put($draftPath, pentestMinimalPngBytes());

    $draftBook = createPentestBook($owner, [
        'title' => 'Private Draft Book',
        'cover_image' => $draftPath,
        'status' => Book::STATUS_DRAFT,
    ]);

    // Guest -> 404
    $this->get("/api/public/covers/{$draftBook->public_token}")->assertStatus(404);
    $this->getJson("/api/public/books/{$draftBook->public_token}")->assertStatus(404);

    // Other author -> 404
    $otherToken = $otherAuthor->createToken('test')->plainTextToken;
    $this->app['auth']->forgetGuards();
    $this->withToken($otherToken)->get("/api/public/covers/{$draftBook->public_token}")->assertStatus(404);

    // Owner -> 200 with private no-store headers
    $ownerToken = $owner->createToken('test')->plainTextToken;
    $this->app['auth']->forgetGuards();
    $this->withToken($ownerToken)->get("/api/public/covers/{$draftBook->public_token}")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // Admin -> 200
    $adminToken = $admin->createToken('test')->plainTextToken;
    $this->app['auth']->forgetGuards();
    $this->withToken($adminToken)->get("/api/public/covers/{$draftBook->public_token}")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // Path traversal attempts in stored cover_image -> 404
    $traversalPaths = [
        '../.env',
        'covers/../../.env',
        'covers/..\\secret.png',
        '/etc/passwd',
        "covers/test\0.png",
    ];

    foreach ($traversalPaths as $badPath) {
        $traversalBook = createPentestBook($owner, [
            'cover_image' => $badPath,
            'status' => Book::STATUS_PUBLISHED,
        ]);

        $this->get("/api/public/covers/{$traversalBook->public_token}")->assertStatus(404);
    }
});

test('numeric_ids_in_urls_cannot_enumerate_books_covers_orders_or_inquiries', function () {
    Storage::fake('local');

    $author = createPentestUser(User::ROLE_AUTHOR, 'Enum Author', 'enum-author');
    $admin = createPentestUser(User::ROLE_ADMIN, 'Enum Admin', 'enum-admin');
    $plan = createPentestPlan();

    $publishedCover = 'covers/enum-pub-'.uniqid('', true).'.png';
    $draftCover = 'covers/enum-draft-'.uniqid('', true).'.png';
    Storage::disk('local')->put($publishedCover, pentestMinimalPngBytes());
    Storage::disk('local')->put($draftCover, pentestMinimalPngBytes());

    $publishedBook = createPentestBook($author, [
        'title' => 'Enumeration Guarded Published Book',
        'cover_image' => $publishedCover,
        'status' => Book::STATUS_PUBLISHED,
    ]);
    $draftBook = createPentestBook($author, [
        'title' => 'Enumeration Guarded Draft Book',
        'cover_image' => $draftCover,
        'status' => Book::STATUS_DRAFT,
    ]);

    $order = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $publishedBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDays(3),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_enum_'.uniqid('', true),
    ]);

    $inquiry = new ContactInquiry([
        'name' => 'Enumeration Reader',
        'email' => 'enum-reader-'.uniqid('', true).'@bookboost.test',
        'message' => 'Testing that numeric inquiry IDs cannot be enumerated.',
    ]);
    $inquiry->status = ContactInquiry::STATUS_PENDING;
    $inquiry->save();

    $authorToken = $author->createToken('test')->plainTextToken;
    $adminToken = $admin->createToken('test')->plainTextToken;

    $assertNotFoundWithoutInternals = function ($response): void {
        $response->assertStatus(404)
            ->assertJson([
                'success' => false,
                'data' => null,
                'error' => 'Resource not found.',
                'meta' => null,
            ]);

        $body = (string) $response->getContent();
        expect($body)->not->toContain('App\\Models')
            ->and($body)->not->toContain('No query results');
    };

    // Public endpoints reject numeric IDs for both published and draft books
    $assertNotFoundWithoutInternals($this->getJson("/api/public/books/{$publishedBook->id}"));
    $assertNotFoundWithoutInternals($this->getJson("/api/public/books/{$draftBook->id}"));
    $assertNotFoundWithoutInternals($this->getJson("/api/public/covers/{$publishedBook->id}"));
    $assertNotFoundWithoutInternals($this->getJson("/api/public/covers/{$draftBook->id}"));

    // Author endpoints reject numeric IDs even for the authenticated record owner
    $this->app['auth']->forgetGuards();
    $assertNotFoundWithoutInternals($this->withToken($authorToken)->getJson("/api/author/books/{$publishedBook->id}"));
    $assertNotFoundWithoutInternals($this->withToken($authorToken)->putJson("/api/author/books/{$publishedBook->id}", [
        'title' => 'Numeric ID Update Attempt',
        'description' => 'Should never resolve via numeric primary key.',
        'price' => '19.99',
    ]));
    $assertNotFoundWithoutInternals($this->withToken($authorToken)->deleteJson("/api/author/books/{$publishedBook->id}"));
    $assertNotFoundWithoutInternals($this->withToken($authorToken)->postJson("/api/author/orders/{$order->id}/confirm"));

    // Admin inquiry reply rejects numeric ID even for an authenticated admin
    $this->app['auth']->forgetGuards();
    $assertNotFoundWithoutInternals($this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->id}/reply", [
        'reply_message' => 'Should never resolve inquiry via numeric ID.',
    ]));

    expect($publishedBook->fresh()->title)->toBe('Enumeration Guarded Published Book')
        ->and($order->fresh()->status)->toBe(PromotionOrder::STATUS_PENDING)
        ->and($inquiry->fresh()->status)->toBe(ContactInquiry::STATUS_PENDING);
});

test('client_cannot_forge_or_overwrite_public_token_via_mass_assignment', function () {
    $forgedToken = 'customForgedToken1234567';

    $author = createPentestUser(User::ROLE_AUTHOR, 'Token Forge Author', 'token-forge');
    $authorToken = $author->createToken('test')->plainTextToken;
    $genre = Genre::updateOrCreate(['slug' => 'romance'], ['name' => 'Romance', 'active' => true]);

    // 1. Create book with forged public_token -> server generates opaque 24-char token
    $createRes = $this->withToken($authorToken)->postJson('/api/author/books', [
        'public_token' => $forgedToken,
        'genre_id' => $genre->id,
        'title' => 'Mass Assignment Token Guard Book',
        'description' => 'Ensuring public_token cannot be supplied by the client on creation.',
        'price' => '16.50',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $createRes->assertCreated();
    $bookId = $createRes->json('data.id');
    $book = Book::findOrFail($bookId);
    $originalToken = $book->public_token;

    expect($originalToken)->not->toBe($forgedToken)
        ->and($originalToken)->toMatch('/^[A-Za-z0-9]{24}$/')
        ->and($createRes->json('data.public_token'))->toBe($originalToken);

    // 2. Update book with forged public_token -> existing token stays immutable
    $updateRes = $this->withToken($authorToken)->putJson("/api/author/books/{$originalToken}", [
        'public_token' => $forgedToken,
        'genre_id' => $genre->id,
        'title' => 'Updated Token Guard Book',
        'description' => 'Ensuring public_token remains immutable during book updates.',
        'price' => '18.50',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $updateRes->assertOk()
        ->assertJsonPath('data.public_token', $originalToken);

    expect($book->fresh()->public_token)->toBe($originalToken)
        ->and($book->fresh()->public_token)->not->toBe($forgedToken);

    // 3. Public contact inquiry with forged public_token -> server generates token
    $contactRes = $this->postJson('/api/public/contact', [
        'public_token' => $forgedToken,
        'name' => 'Token Guard Reader',
        'email' => 'token-guard-'.uniqid('', true).'@bookboost.test',
        'message' => 'Checking that contact inquiry public_token cannot be mass-assigned.',
    ]);

    $contactRes->assertCreated();
    $inquiry = ContactInquiry::findOrFail($contactRes->json('data.inquiry.id'));

    expect($inquiry->public_token)->not->toBe($forgedToken)
        ->and($inquiry->public_token)->toMatch('/^[A-Za-z0-9]{24}$/');
});

test('malformed_sqli_xss_null_byte_and_oversized_tokens_return_404_or_422_without_500', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $author = createPentestUser(User::ROLE_AUTHOR, 'Fuzz Author', 'fuzz-author');
    $checkoutAuthor = createPentestUser(User::ROLE_AUTHOR, 'Fuzz Checkout Author', 'fuzz-checkout');
    $admin = createPentestUser(User::ROLE_ADMIN, 'Fuzz Admin', 'fuzz-admin');
    $plan = createPentestPlan();

    $authorToken = $author->createToken('test')->plainTextToken;
    $checkoutToken = $checkoutAuthor->createToken('test')->plainTextToken;
    $adminToken = $admin->createToken('test')->plainTextToken;
    $today = CarbonImmutable::today()->toDateString();

    $stringPayloads = [
        "' OR '1'='1",
        '<script>alert(1)</script>',
        str_repeat('a', 500),
        "abc\0def",
    ];

    $assertSafeRejection = function ($response): void {
        expect($response->status())->toBeIn([404, 422]);

        $body = (string) $response->getContent();
        $forbiddenFragments = [
            'SQLSTATE',
            'PDOException',
            'QueryException',
            'App\\Models',
            'Stack trace',
            'Data too long',
            'Illegal mix of collations',
            'No query results',
        ];

        foreach ($forbiddenFragments as $fragment) {
            expect($body)->not->toContain($fragment);
        }
    };

    // Fuzz URL route parameters on public, author, and admin endpoints
    foreach ($stringPayloads as $rawPayload) {
        $encoded = rawurlencode($rawPayload);

        $assertSafeRejection($this->getJson("/api/public/books/{$encoded}"));
        $assertSafeRejection($this->getJson("/api/public/covers/{$encoded}"));

        $this->app['auth']->forgetGuards();
        $assertSafeRejection($this->withToken($authorToken)->getJson("/api/author/books/{$encoded}"));
        $assertSafeRejection($this->withToken($authorToken)->postJson("/api/author/orders/{$encoded}/confirm"));

        $this->app['auth']->forgetGuards();
        $assertSafeRejection($this->withToken($adminToken)->postJson("/api/admin/inquiries/{$encoded}/reply", [
            'reply_message' => 'Fuzz test reply payload.',
        ]));
    }

    // Fuzz checkout book_token with strings, null byte, oversized string, and array payload
    $checkoutPayloads = array_merge($stringPayloads, [['array']]);
    $this->app['auth']->forgetGuards();

    foreach ($checkoutPayloads as $bookTokenPayload) {
        $res = $this->withToken($checkoutToken)->postJson('/api/author/checkout', [
            'book_token' => $bookTokenPayload,
            'plan_id' => $plan->id,
            'promotion_date' => $today,
        ]);

        $assertSafeRejection($res);
        expect($res->status())->toBe(422);
    }

    expect($gateway->getCreatedIntents())->toHaveCount(0);
});

test('cross-author, admin, and guest idor checks block promotion eligibility, checkout, order cancel, book update, and admin genres', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);
    $gateway->setDefaultStatus('requires_payment_method');

    $owner = createPentestUser(User::ROLE_AUTHOR, 'Promo IDOR Owner', 'promo-idor-owner');
    $intruder = createPentestUser(User::ROLE_AUTHOR, 'Promo IDOR Intruder', 'promo-idor-intruder');
    $admin = createPentestUser(User::ROLE_ADMIN, 'Promo IDOR Admin', 'promo-idor-admin');

    $genre = Genre::updateOrCreate(['slug' => 'romance'], ['name' => 'Romance', 'active' => true]);
    $ownerBook = createPentestBook($owner, [
        'genre_id' => $genre->id,
        'title' => 'Protected Promo Book',
        'price' => '19.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);
    $plan = createPentestPlan();

    $ownerOrder = PromotionOrder::create([
        'user_id' => $owner->id,
        'book_id' => $ownerBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDays($plan->duration_days),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_promo_idor_'.uniqid('', true),
        'expires_at' => now()->addMinutes(25),
    ]);

    $intruderToken = $intruder->createToken('test')->plainTextToken;
    $adminToken = $admin->createToken('test')->plainTextToken;

    // 1. Unauthenticated guests -> 401
    $this->getJson("/api/author/books/{$ownerBook->public_token}/promotion-eligibility")->assertStatus(401);
    $this->postJson("/api/author/orders/{$ownerOrder->public_token}/cancel")->assertStatus(401);
    $this->getJson('/api/admin/genres')->assertStatus(401);
    $this->postJson('/api/admin/genres', ['name' => 'Guest Genre'])->assertStatus(401);
    $this->patchJson("/api/admin/genres/{$genre->id}", ['name' => 'Guest Edit'])->assertStatus(401);
    $this->deleteJson("/api/admin/genres/{$genre->id}")->assertStatus(401);

    // 2. Cross-author IDOR (Author B) -> 403 on Author A's resources and on all admin genre routes
    $this->app['auth']->forgetGuards();
    $this->withToken($intruderToken)
        ->getJson("/api/author/books/{$ownerBook->public_token}/promotion-eligibility")
        ->assertStatus(403);
    $this->withToken($intruderToken)
        ->postJson('/api/author/checkout', [
            'book_token' => $ownerBook->public_token,
            'plan_id' => $plan->id,
            'promotion_date' => CarbonImmutable::today()->toDateString(),
        ])
        ->assertStatus(403);
    $this->withToken($intruderToken)
        ->postJson("/api/author/orders/{$ownerOrder->public_token}/cancel")
        ->assertStatus(403);
    $this->withToken($intruderToken)
        ->putJson("/api/author/books/{$ownerBook->public_token}", [
            'genre_id' => $genre->id,
            'title' => 'IDOR Overwrite Attempt',
            'description' => 'Intruder attempting to overwrite another author book.',
            'price' => '9.99',
        ])
        ->assertStatus(403);

    $this->withToken($intruderToken)->getJson('/api/admin/genres')->assertStatus(403);
    $this->withToken($intruderToken)->postJson('/api/admin/genres', ['name' => 'Author Genre Attempt'])->assertStatus(403);
    $this->withToken($intruderToken)->patchJson("/api/admin/genres/{$genre->id}", ['active' => false])->assertStatus(403);
    $this->withToken($intruderToken)->deleteJson("/api/admin/genres/{$genre->id}")->assertStatus(403);

    // 3. Admin cannot access author-scoped promotion eligibility or order cancel routes -> 403
    $this->app['auth']->forgetGuards();
    $this->withToken($adminToken)
        ->getJson("/api/author/books/{$ownerBook->public_token}/promotion-eligibility")
        ->assertStatus(403);
    $this->withToken($adminToken)
        ->postJson("/api/author/orders/{$ownerOrder->public_token}/cancel")
        ->assertStatus(403);

    expect($ownerBook->fresh()->title)->toBe('Protected Promo Book')
        ->and($ownerOrder->fresh()->status)->toBe(PromotionOrder::STATUS_PENDING)
        ->and($genre->fresh()->active)->toBeTrue()
        ->and($gateway->getCreatedIntents())->toHaveCount(0)
        ->and($gateway->getCancelledIntents())->toHaveCount(0);
});

test('numeric ids are rejected with 404 on promotion eligibility and order cancel endpoints', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);

    $author = createPentestUser(User::ROLE_AUTHOR, 'Numeric Probe Author', 'num-probe');
    $book = createPentestBook($author, ['title' => 'Numeric Probe Book']);
    $plan = createPentestPlan();

    $order = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDays($plan->duration_days),
        'amount' => $plan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_num_probe_'.uniqid('', true),
    ]);

    $authorToken = $author->createToken('test')->plainTextToken;

    $assertSafeNotFound = function ($response): void {
        $response->assertStatus(404)
            ->assertJson([
                'success' => false,
                'data' => null,
                'error' => 'Resource not found.',
                'meta' => null,
            ]);

        $body = (string) $response->getContent();
        expect($body)->not->toContain('App\\Models')
            ->and($body)->not->toContain('No query results');
    };

    $this->app['auth']->forgetGuards();
    $assertSafeNotFound($this->withToken($authorToken)->getJson("/api/author/books/{$book->id}/promotion-eligibility"));
    $assertSafeNotFound($this->withToken($authorToken)->postJson("/api/author/orders/{$order->id}/cancel"));

    // Checkout rejects numeric ID supplied in book_token with 422
    $this->withToken($authorToken)->postJson('/api/author/checkout', [
        'book_token' => (string) $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['book_token']]);

    expect($order->fresh()->status)->toBe(PromotionOrder::STATUS_PENDING)
        ->and($gateway->getCancelledIntents())->toHaveCount(0);
});

test('parameter tampering and mass assignment cannot spoof checkout fields, invalid genres, or admin genre payloads', function () {
    $gateway = new FakePaymentGateway;
    $this->app->instance(PaymentGatewayInterface::class, $gateway);
    $gateway->setDefaultStatus('requires_payment_method');

    $author = createPentestUser(User::ROLE_AUTHOR, 'Tamper Author', 'tamper-author');
    $victim = createPentestUser(User::ROLE_AUTHOR, 'Tamper Victim', 'tamper-victim');
    $admin = createPentestUser(User::ROLE_ADMIN, 'Tamper Admin', 'tamper-admin');

    $activeGenre = Genre::updateOrCreate(['slug' => 'romance'], ['name' => 'Romance', 'active' => true]);
    $inactiveGenre = Genre::create([
        'name' => 'Tamper Inactive Genre '.uniqid(),
        'slug' => 'tamper-inactive-'.uniqid(),
        'active' => false,
    ]);

    $book = createPentestBook($author, [
        'genre_id' => $activeGenre->id,
        'title' => 'Tamper Test Book',
        'price' => '19.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $plan = PromotionPlan::create([
        'name' => 'Tamper Guard Plan',
        'slug' => 'tamper-guard-plan-'.uniqid('', true),
        'price' => '49.00',
        'description' => 'Server-priced promotion plan.',
        'duration_days' => 3,
        'active' => true,
        'all_genres' => true,
        'requires_free_book' => false,
        'cooldown_days' => 30,
    ]);

    $authorToken = $author->createToken('test')->plainTextToken;
    $adminToken = $admin->createToken('test')->plainTextToken;
    $forgedOrderToken = 'forgedOrderToken12345678';

    // 1. Checkout parameter tampering & mass-assignment
    $this->app['auth']->forgetGuards();
    $checkoutRes = $this->withToken($authorToken)->postJson('/api/author/checkout', [
        'id' => 999999,
        'public_token' => $forgedOrderToken,
        'user_id' => $victim->id,
        'amount' => '0.01',
        'status' => PromotionOrder::STATUS_PAID,
        'paid_at' => now()->toISOString(),
        'book_token' => $book->public_token,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today()->toDateString(),
    ]);

    $checkoutRes->assertCreated();
    $createdOrder = PromotionOrder::findOrFail($checkoutRes->json('data.order.id'));

    expect($createdOrder->id)->not->toBe(999999)
        ->and($createdOrder->public_token)->not->toBe($forgedOrderToken)
        ->and($createdOrder->public_token)->toMatch('/^[A-Za-z0-9]{24}$/')
        ->and($createdOrder->user_id)->toBe($author->id)
        ->and($createdOrder->user_id)->not->toBe($victim->id)
        ->and($createdOrder->amount)->toBe('49.00')
        ->and($createdOrder->status)->toBe(PromotionOrder::STATUS_PENDING)
        ->and($createdOrder->paid_at)->toBeNull();

    $createdIntents = $gateway->getCreatedIntents();
    expect($createdIntents)->toHaveCount(1)
        ->and($createdIntents[0]['amount_cents'])->toBe(4900);

    // 2. Non-existent and inactive genre_id rejected with 422 on book create and update
    $this->withToken($authorToken)->postJson('/api/author/books', [
        'title' => 'Missing Genre Book',
        'description' => 'Book referencing a non-existent genre id.',
        'genre_id' => 999999,
        'price' => '12.00',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    $this->withToken($authorToken)->postJson('/api/author/books', [
        'title' => 'Inactive Genre Book',
        'description' => 'Book referencing an inactive genre id.',
        'genre_id' => $inactiveGenre->id,
        'price' => '12.00',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    $this->withToken($authorToken)->putJson("/api/author/books/{$book->public_token}", [
        'title' => 'Tamper Update Bad Genre',
        'description' => 'Updating book with non-existent genre id.',
        'genre_id' => 999999,
        'price' => '19.99',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    $this->withToken($authorToken)->putJson("/api/author/books/{$book->public_token}", [
        'title' => 'Tamper Update Inactive Genre',
        'description' => 'Updating book with inactive genre id.',
        'genre_id' => $inactiveGenre->id,
        'price' => '19.99',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    expect($book->fresh()->genre_id)->toBe($activeGenre->id);

    // 3. XSS/SQLi payloads & id/slug mass-assignment on /api/admin/genres (store & update)
    $this->app['auth']->forgetGuards();
    $initialGenreCount = Genre::count();

    // Pure script tags strip to empty string -> 422
    $this->withToken($adminToken)->postJson('/api/admin/genres', [
        'name' => '<script></script>',
    ])->assertStatus(422);

    // XSS payload stripped and client-supplied id/slug ignored
    $xssSuffix = uniqid();
    $xssGenreRes = $this->withToken($adminToken)->postJson('/api/admin/genres', [
        'id' => 999999,
        'public_token' => 'ignoredToken123456789012',
        'slug' => 'tampered-custom-slug',
        'name' => "<script>alert(1)</script>Speculative {$xssSuffix}",
    ]);

    $xssGenreRes->assertCreated();
    $createdGenre = Genre::findOrFail($xssGenreRes->json('data.id'));

    expect($createdGenre->id)->not->toBe(999999)
        ->and($createdGenre->name)->not->toContain('<script>')
        ->and($createdGenre->slug)->not->toBe('tampered-custom-slug');

    $originalGenreSlug = $createdGenre->slug;

    // SQLi payload is parameterized safely without executing SQL or dropping tables
    $sqliRes = $this->withToken($adminToken)->postJson('/api/admin/genres', [
        'name' => "' OR 1=1 -- ".uniqid(),
    ]);
    $sqliRes->assertCreated();
    expect(Genre::count())->toBe($initialGenreCount + 2);

    // Update endpoint strips XSS, ignores mass-assigned id/slug, and handles SQLi safely
    $updateXssRes = $this->withToken($adminToken)->patchJson("/api/admin/genres/{$createdGenre->id}", [
        'id' => 999999,
        'slug' => 'hijacked-slug',
        'name' => '<svg onload=alert(1)>Clean Genre '.$xssSuffix,
    ]);

    $updateXssRes->assertOk()
        ->assertJsonPath('data.id', $createdGenre->id)
        ->assertJsonPath('data.slug', $originalGenreSlug);

    expect($createdGenre->fresh()->name)->toBe('Clean Genre '.$xssSuffix)
        ->and($createdGenre->fresh()->slug)->toBe($originalGenreSlug);

    $this->withToken($adminToken)->patchJson("/api/admin/genres/{$createdGenre->id}", [
        'name' => "'; DROP TABLE genres;-- ".$xssSuffix,
    ])->assertOk();

    expect(Genre::count())->toBe($initialGenreCount + 2);
});

test('raw api payloads cannot bypass active or pending promotion edit locks on price, genre_id, or status', function () {
    $author = createPentestUser(User::ROLE_AUTHOR, 'Lock Bypass Author', 'lock-bypass');
    $authorToken = $author->createToken('test')->plainTextToken;

    $romanceGenre = Genre::updateOrCreate(['slug' => 'romance'], ['name' => 'Romance', 'active' => true]);
    $horrorGenre = Genre::updateOrCreate(['slug' => 'horror'], ['name' => 'Horror', 'active' => true]);

    $permaFreePlan = PromotionPlan::create([
        'name' => 'Perma Free',
        'slug' => 'perma-free-pentest-'.uniqid(),
        'price' => '15.00',
        'description' => 'Requires $0.00 price.',
        'duration_days' => 1,
        'active' => true,
        'all_genres' => true,
        'requires_free_book' => true,
        'cooldown_days' => 30,
    ]);

    $pillowtalkPlan = PromotionPlan::create([
        'name' => 'Pillowtalkbooks',
        'slug' => 'pillowtalkbooks-pentest-'.uniqid(),
        'price' => '19.00',
        'description' => 'Romance-only promotion.',
        'duration_days' => 1,
        'active' => true,
        'all_genres' => false,
        'requires_free_book' => false,
        'cooldown_days' => 30,
    ]);
    $pillowtalkPlan->genres()->sync([$romanceGenre->id]);

    $book = createPentestBook($author, [
        'genre_id' => $romanceGenre->id,
        'title' => 'Locked Free Romance Book',
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $today = CarbonImmutable::today();

    // 1. Active paid Perma Free promotion blocks raising price to 0.01 and switching to draft
    $paidPermaOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $permaFreePlan->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDays(1),
        'amount' => $permaFreePlan->price,
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_lock_perma_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $this->app['auth']->forgetGuards();
    $this->withToken($authorToken)->putJson("/api/author/books/{$book->public_token}", [
        'genre_id' => $romanceGenre->id,
        'title' => 'Locked Free Romance Book',
        'description' => 'Attempting to raise price to 0.01 during active Perma Free promo.',
        'price' => '0.01',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['price']]);

    $this->withToken($authorToken)->putJson("/api/author/books/{$book->public_token}", [
        'genre_id' => $romanceGenre->id,
        'title' => 'Locked Free Romance Book',
        'description' => 'Attempting to switch status to draft during active Perma Free promo.',
        'price' => '0.00',
        'status' => Book::STATUS_DRAFT,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['status']]);

    expect($book->fresh()->price)->toBe('0.00')
        ->and($book->fresh()->status)->toBe(Book::STATUS_PUBLISHED);

    // 2. Live pending Pillowtalkbooks promotion blocks changing genre_id, switching to draft, and combined multi-field bypass
    $paidPermaOrder->update(['promotion_ends_at' => $today->subDay()]);

    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $pillowtalkPlan->id,
        'promotion_date' => $today->addDays(5),
        'promotion_ends_at' => $today->addDays(6),
        'amount' => $pillowtalkPlan->price,
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_lock_pillow_'.uniqid('', true),
        'expires_at' => now()->addMinutes(20),
    ]);

    $this->withToken($authorToken)->putJson("/api/author/books/{$book->public_token}", [
        'genre_id' => $horrorGenre->id,
        'title' => 'Locked Free Romance Book',
        'description' => 'Attempting to change genre_id during pending Pillowtalkbooks promo.',
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    $this->withToken($authorToken)->putJson("/api/author/books/{$book->public_token}", [
        'genre_id' => $romanceGenre->id,
        'title' => 'Locked Free Romance Book',
        'description' => 'Attempting to switch to draft during pending Pillowtalkbooks promo.',
        'price' => '0.00',
        'status' => Book::STATUS_DRAFT,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['status']]);

    // Also restore active Perma Free lock and verify simultaneous bypass of price + genre_id + status fails on all 3 fields
    $paidPermaOrder->update(['promotion_ends_at' => $today->addDays(2)]);

    $this->withToken($authorToken)->putJson("/api/author/books/{$book->public_token}", [
        'genre_id' => $horrorGenre->id,
        'title' => 'Simultaneous Bypass Attempt',
        'description' => 'Attempting to bypass price, genre_id, and status together.',
        'price' => '0.01',
        'status' => Book::STATUS_DRAFT,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['price', 'genre_id', 'status']]);

    $freshBook = $book->fresh();
    expect($freshBook->price)->toBe('0.00')
        ->and($freshBook->genre_id)->toBe($romanceGenre->id)
        ->and($freshBook->status)->toBe(Book::STATUS_PUBLISHED)
        ->and($freshBook->title)->toBe('Locked Free Romance Book');
});
