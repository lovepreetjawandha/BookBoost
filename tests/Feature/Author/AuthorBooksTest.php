<?php

use App\Models\Book;
use App\Models\Genre;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\PublicCatalogCache;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

function createAuthorBooksTestUser(string $role = User::ROLE_AUTHOR, string $name = 'Author User', string $prefix = 'author-crud'): User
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

function ensureAuthorBooksTestGenre(string $slug = 'romance', string $name = 'Romance', bool $active = true): Genre
{
    return Genre::updateOrCreate(
        ['slug' => $slug],
        ['name' => $name, 'active' => $active]
    );
}

function createAuthorBooksTestBook(User $author, array $overrides = []): Book
{
    $genreId = $overrides['genre_id'] ?? ensureAuthorBooksTestGenre()->id;

    return Book::create(array_merge([
        'user_id' => $author->id,
        'genre_id' => $genreId,
        'title' => 'Author Book '.uniqid('', true),
        'description' => 'A detailed book description for testing.',
        'cover_image' => null,
        'price' => '19.99',
        'status' => Book::STATUS_PUBLISHED,
    ], $overrides));
}

test('author_can_create_update_with_multipart_and_delete_own_book', function () {
    Storage::fake('local');

    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Primary Author', 'primary');
    $otherAuthor = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Other Author', 'other');

    $genre = ensureAuthorBooksTestGenre();
    $otherBook = createAuthorBooksTestBook($otherAuthor, ['title' => 'Other Author Book']);
    $existingOwnBook = createAuthorBooksTestBook($author, ['title' => 'Existing Own Book']);

    $token = $author->createToken('test')->plainTextToken;
    $initialCacheVersion = PublicCatalogCache::version();

    // Create with multipart cover image and HTML tags that must be stripped
    $originalUpload = UploadedFile::fake()->image('malicious-client-name.png', 300, 450);

    $createResponse = $this->withToken($token)->post('/api/author/books', [
        'title' => '  <b>The Clockwork</b> <script>x</script>Atlas  ',
        'description' => '<p>A thrilling <strong>steamboat</strong> adventure across uncharted islands.</p>',
        'genre_id' => $genre->id,
        'price' => '24.50',
        'status' => Book::STATUS_PUBLISHED,
        'cover_image' => $originalUpload,
    ], ['Accept' => 'application/json']);

    $createResponse->assertCreated()
        ->assertJson([
            'success' => true,
            'data' => [
                'title' => 'The Clockwork xAtlas',
                'description' => 'A thrilling steamboat adventure across uncharted islands.',
                'price' => '24.50',
                'status' => Book::STATUS_PUBLISHED,
                'author' => [
                    'id' => $author->id,
                    'name' => 'Primary Author',
                ],
            ],
            'error' => null,
            'meta' => null,
        ]);

    $createdBookId = $createResponse->json('data.id');
    $createdBook = Book::findOrFail($createdBookId);
    $createdBookToken = $createdBook->public_token;
    $firstCoverPath = $createdBook->cover_image;

    expect($createResponse->json('data.public_token'))->toBe($createdBookToken)
        ->and($createResponse->json('data.cover_url'))->toBe("/api/public/covers/{$createdBookToken}")
        ->and($firstCoverPath)->toBeString()
        ->and($firstCoverPath)->toMatch('/^covers\/[0-9a-f\-]{36}\.png$/')
        ->and($firstCoverPath)->not->toContain('malicious-client-name')
        ->and(Storage::disk('local')->exists($firstCoverPath))->toBeTrue()
        ->and(PublicCatalogCache::version())->toBeGreaterThan($initialCacheVersion);

    // List own books with pagination and zero N+1
    DB::flushQueryLog();
    DB::enableQueryLog();
    $listResponse = $this->withToken($token)->getJson('/api/author/books?per_page=10');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $listResponse->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
        ])
        ->assertJsonStructure([
            'success',
            'data',
            'error',
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        ]);

    $returnedIds = collect($listResponse->json('data'))->pluck('id')->all();
    expect($returnedIds)->toContain($createdBookId, $existingOwnBook->id)
        ->and($returnedIds)->not->toContain($otherBook->id)
        ->and(count($queries))->toBeLessThanOrEqual(8);

    // Show own book
    $this->withToken($token)->getJson("/api/author/books/{$createdBookToken}")
        ->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'id' => $createdBookId,
                'public_token' => $createdBookToken,
                'title' => 'The Clockwork xAtlas',
                'cover_url' => "/api/public/covers/{$createdBookToken}",
            ],
            'error' => null,
        ]);

    // Update via POST + _method=PUT with new multipart cover image
    $versionBeforeUpdate = PublicCatalogCache::version();
    $replacementUpload = UploadedFile::fake()->image('new-cover.jpg', 320, 480);

    $updateResponse = $this->withToken($token)->post("/api/author/books/{$createdBookToken}", [
        '_method' => 'PUT',
        'title' => '<i>Updated Clockwork Atlas</i>',
        'description' => '<p>Updated comprehensive description for the revised edition.</p>',
        'genre_id' => $genre->id,
        'price' => '29.99',
        'status' => Book::STATUS_DRAFT,
        'cover_image' => $replacementUpload,
    ], ['Accept' => 'application/json']);

    $updateResponse->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'id' => $createdBookId,
                'public_token' => $createdBookToken,
                'title' => 'Updated Clockwork Atlas',
                'description' => 'Updated comprehensive description for the revised edition.',
                'price' => '29.99',
                'status' => Book::STATUS_DRAFT,
                'cover_url' => "/api/public/covers/{$createdBookToken}",
            ],
            'error' => null,
        ]);

    $createdBook->refresh();
    $secondCoverPath = $createdBook->cover_image;

    expect($secondCoverPath)->toMatch('/^covers\/[0-9a-f\-]{36}\.jpg$/')
        ->and($secondCoverPath)->not->toBe($firstCoverPath)
        ->and(Storage::disk('local')->exists($firstCoverPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($secondCoverPath))->toBeTrue()
        ->and(PublicCatalogCache::version())->toBeGreaterThan($versionBeforeUpdate);

    // Update via PUT without cover_image preserves existing cover
    $this->withToken($token)->putJson("/api/author/books/{$createdBookToken}", [
        'title' => 'Updated Without Cover Change',
        'description' => 'Keeping the existing cover file intact on metadata update.',
        'genre_id' => $genre->id,
        'price' => '19.00',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertOk();

    $createdBook->refresh();
    expect($createdBook->cover_image)->toBe($secondCoverPath)
        ->and(Storage::disk('local')->exists($secondCoverPath))->toBeTrue();

    // Delete own book
    $versionBeforeDelete = PublicCatalogCache::version();

    $this->withToken($token)->deleteJson("/api/author/books/{$createdBookToken}")
        ->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
        ]);

    expect(Book::find($createdBookId))->toBeNull()
        ->and(Storage::disk('local')->exists($secondCoverPath))->toBeFalse()
        ->and(PublicCatalogCache::version())->toBeGreaterThan($versionBeforeDelete);
});

test('author_cannot_view_update_or_delete_another_authors_book', function () {
    $owner = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Owner', 'idor-owner');
    $intruder = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Intruder', 'idor-intruder');

    $ownersBook = createAuthorBooksTestBook($owner, ['title' => 'Private Manuscript']);
    $intruderToken = $intruder->createToken('test')->plainTextToken;

    $this->withToken($intruderToken)->getJson("/api/author/books/{$ownersBook->public_token}")
        ->assertStatus(403)
        ->assertJson(['success' => false, 'data' => null]);

    $this->withToken($intruderToken)->putJson("/api/author/books/{$ownersBook->public_token}", [
        'title' => 'Hijacked Title',
        'description' => 'Attempted unauthorized update payload.',
        'price' => '1.00',
    ])
        ->assertStatus(403)
        ->assertJson(['success' => false, 'data' => null]);

    $this->withToken($intruderToken)->post("/api/author/books/{$ownersBook->public_token}", [
        '_method' => 'PUT',
        'title' => 'Hijacked Multipart Title',
        'description' => 'Attempted unauthorized multipart update.',
        'price' => '1.00',
    ], ['Accept' => 'application/json'])
        ->assertStatus(403)
        ->assertJson(['success' => false, 'data' => null]);

    $this->withToken($intruderToken)->deleteJson("/api/author/books/{$ownersBook->public_token}")
        ->assertStatus(403)
        ->assertJson(['success' => false, 'data' => null]);

    // Invalid payload on another author's book must still return 403 before 422 validation
    $this->withToken($intruderToken)->putJson("/api/author/books/{$ownersBook->public_token}", [
        'title' => '',
        'description' => 'bad',
        'price' => '-5',
        'status' => 'bogus',
    ])
        ->assertStatus(403)
        ->assertJson(['success' => false, 'data' => null]);

    $this->withToken($intruderToken)->post("/api/author/books/{$ownersBook->public_token}", [
        '_method' => 'PUT',
        'title' => '',
        'description' => 'bad',
        'price' => '-5',
    ], ['Accept' => 'application/json'])
        ->assertStatus(403)
        ->assertJson(['success' => false, 'data' => null]);

    expect(Book::find($ownersBook->id)?->title)->toBe('Private Manuscript');
});

test('admin_cannot_access_author_book_routes', function () {
    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Book Author', 'admin-block-author');
    $admin = createAuthorBooksTestUser(User::ROLE_ADMIN, 'Platform Admin', 'admin-block-admin');
    $book = createAuthorBooksTestBook($author);

    // Unauthenticated returns 401
    $this->getJson('/api/author/books')->assertStatus(401);

    $adminToken = $admin->createToken('test')->plainTextToken;

    $this->withToken($adminToken)->getJson('/api/author/books')->assertStatus(403);
    $this->withToken($adminToken)->postJson('/api/author/books', [
        'title' => 'Admin Book Attempt',
        'description' => 'Admins should not create books on author routes.',
        'price' => '10.00',
    ])->assertStatus(403);
    $this->withToken($adminToken)->getJson("/api/author/books/{$book->public_token}")->assertStatus(403);
    $this->withToken($adminToken)->putJson("/api/author/books/{$book->public_token}", [
        'title' => 'Admin Edit Attempt',
        'description' => 'Admins should not edit books on author routes.',
        'price' => '10.00',
    ])->assertStatus(403);
    $this->withToken($adminToken)->deleteJson("/api/author/books/{$book->public_token}")->assertStatus(403);
});

test('upload_rejects_non_image_or_spoofed_php_payload_and_oversized_files', function () {
    Storage::fake('local');

    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Upload Tester', 'upload-sec');
    $token = $author->createToken('test')->plainTextToken;
    $genre = ensureAuthorBooksTestGenre();

    // 1. Plain PHP payload renamed to .jpg
    $spoofedPhp = UploadedFile::fake()->createWithContent('shell.jpg', '<?php system($_GET["cmd"]); ?>');

    $this->withToken($token)->post('/api/author/books', [
        'title' => 'Valid Book Title',
        'description' => 'Valid description with more than ten characters.',
        'genre_id' => $genre->id,
        'price' => '12.50',
        'cover_image' => $spoofedPhp,
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['cover_image']])
        ->assertJson(['success' => false]);

    // 2. Polyglot JPEG magic bytes + PHP payload renamed to .jpg
    $polyglotJpg = UploadedFile::fake()->createWithContent('polyglot.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF<?php phpinfo(); ?>");

    $this->withToken($token)->post('/api/author/books', [
        'title' => 'Valid Book Title Two',
        'description' => 'Valid description with more than ten characters.',
        'genre_id' => $genre->id,
        'price' => '12.50',
        'cover_image' => $polyglotJpg,
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['cover_image']])
        ->assertJson(['success' => false]);

    // 3. Oversized valid image (> 2048 KB)
    $oversized = UploadedFile::fake()->image('huge.png', 100, 100)->size(2050);

    $this->withToken($token)->post('/api/author/books', [
        'title' => 'Valid Book Title Three',
        'description' => 'Valid description with more than ten characters.',
        'genre_id' => $genre->id,
        'price' => '12.50',
        'cover_image' => $oversized,
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['cover_image']])
        ->assertJson(['success' => false]);

    // 4. Empty HTML tags after stripping fail min validation
    $this->withToken($token)->postJson('/api/author/books', [
        'title' => '<b></b>',
        'description' => '<script></script>ok',
        'price' => '-5',
        'status' => 'archived',
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['title', 'description', 'price', 'status']]);
});

test('cannot_delete_book_that_has_paid_promotion_orders', function () {
    Storage::fake('local');

    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Promoted Author', 'promo-guard');
    $token = $author->createToken('test')->plainTextToken;

    $plan = PromotionPlan::create([
        'name' => 'Test Plan',
        'slug' => 'test-plan-'.uniqid('', true),
        'price' => '49.00',
        'description' => 'Test plan',
        'duration_days' => 3,
        'active' => true,
    ]);

    $coverPath = 'covers/protected-'.uniqid('', true).'.png';
    Storage::disk('local')->put($coverPath, 'fake-png-bytes');

    $paidBook = createAuthorBooksTestBook($author, ['cover_image' => $coverPath]);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $paidBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDays(3),
        'amount' => '49.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_paid_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $this->withToken($token)->deleteJson("/api/author/books/{$paidBook->public_token}")
        ->assertStatus(409)
        ->assertJson([
            'success' => false,
            'data' => null,
            'error' => 'Cannot delete a book with paid promotion orders.',
            'meta' => null,
        ]);

    expect(Book::find($paidBook->id))->not->toBeNull()
        ->and(Storage::disk('local')->exists($coverPath))->toBeTrue();

    // Pending promotion orders do NOT block deletion
    $pendingBook = createAuthorBooksTestBook($author);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $pendingBook->id,
        'plan_id' => $plan->id,
        'promotion_date' => CarbonImmutable::today(),
        'promotion_ends_at' => CarbonImmutable::today()->addDays(3),
        'amount' => '49.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_pending_'.uniqid('', true),
    ]);

    $this->withToken($token)->deleteJson("/api/author/books/{$pendingBook->public_token}")
        ->assertOk()
        ->assertJson(['success' => true]);

    expect(Book::find($pendingBook->id))->toBeNull();
});

test('cover_lifecycle_cleans_up_new_upload_and_preserves_prior_cover_when_db_write_fails', function () {
    Storage::fake('local');

    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Lifecycle Author', 'cover-lifecycle');
    $token = $author->createToken('test')->plainTextToken;
    $genre = ensureAuthorBooksTestGenre();

    // 1. Store fails during DB create -> newly uploaded cover file must be cleaned up
    $failCreate = true;
    Book::creating(function () use (&$failCreate): void {
        if ($failCreate) {
            throw new RuntimeException('Simulated DB create failure');
        }
    });

    try {
        $this->withToken($token)->post('/api/author/books', [
            'title' => 'Failed Store Book',
            'description' => 'Valid book description for failed store lifecycle test.',
            'genre_id' => $genre->id,
            'price' => '19.99',
            'cover_image' => UploadedFile::fake()->image('store-fail.png', 200, 300),
        ], ['Accept' => 'application/json'])
            ->assertStatus(500);
    } finally {
        $failCreate = false;
    }

    expect(Storage::disk('local')->allFiles('covers'))->toBeEmpty();

    // 2. Update fails during DB update -> prior cover remains intact and replacement upload is deleted
    $existingCoverPath = 'covers/existing-'.uniqid('', true).'.png';
    Storage::disk('local')->put($existingCoverPath, 'original-cover-bytes');

    $book = createAuthorBooksTestBook($author, [
        'title' => 'Existing Cover Book',
        'cover_image' => $existingCoverPath,
    ]);

    $failUpdate = true;
    Book::updating(function () use (&$failUpdate): void {
        if ($failUpdate) {
            throw new RuntimeException('Simulated DB update failure');
        }
    });

    try {
        $this->withToken($token)->post("/api/author/books/{$book->public_token}", [
            '_method' => 'PUT',
            'title' => 'Attempted Replacement Title',
            'description' => 'Valid book description for failed update lifecycle test.',
            'genre_id' => $genre->id,
            'price' => '24.99',
            'cover_image' => UploadedFile::fake()->image('update-fail.png', 200, 300),
        ], ['Accept' => 'application/json'])
            ->assertStatus(500);
    } finally {
        $failUpdate = false;
    }

    expect(Storage::disk('local')->exists($existingCoverPath))->toBeTrue()
        ->and(Storage::disk('local')->allFiles('covers'))->toBe([$existingCoverPath])
        ->and($book->fresh()->title)->toBe('Existing Cover Book')
        ->and($book->fresh()->cover_image)->toBe($existingCoverPath);
});

function createAuthorTestImageBytes(string $format): string
{
    $image = imagecreatetruecolor(12, 16);

    try {
        ob_start();
        match ($format) {
            'gif' => imagegif($image),
            'bmp' => imagebmp($image),
            'avif' => imageavif($image),
            'webp' => imagewebp($image),
            'jpg', 'jpeg' => imagejpeg($image),
            default => imagepng($image),
        };

        return (string) ob_get_clean();
    } finally {
        imagedestroy($image);
    }
}

test('author_can_upload_additional_allowed_image_formats_and_cover_version_changes_on_replace', function () {
    Storage::fake('local');

    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Format Author', 'format-author');
    $token = $author->createToken('test')->plainTextToken;
    $genre = ensureAuthorBooksTestGenre();

    $bookWithoutCover = $this->withToken($token)->postJson('/api/author/books', [
        'title' => 'No Cover Yet',
        'description' => 'Book created without a cover image first.',
        'genre_id' => $genre->id,
        'price' => '15.00',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertCreated();

    expect($bookWithoutCover->json('data.cover_url'))->toBeNull()
        ->and($bookWithoutCover->json('data.cover_version'))->toBeNull();

    $bookToken = $bookWithoutCover->json('data.public_token');
    $previousVersion = null;

    foreach (['gif', 'bmp', 'avif', 'jpg'] as $ext) {
        $upload = UploadedFile::fake()->createWithContent(
            "sample-cover.{$ext}",
            createAuthorTestImageBytes($ext)
        );

        $updateResponse = $this->withToken($token)->post("/api/author/books/{$bookToken}", [
            '_method' => 'PUT',
            'title' => "Book With {$ext} Cover",
            'description' => 'Book description updated alongside cover format replacement.',
            'genre_id' => $genre->id,
            'price' => '18.50',
            'status' => Book::STATUS_PUBLISHED,
            'cover_image' => $upload,
        ], ['Accept' => 'application/json']);

        $updateResponse->assertOk();

        $coverVersion = $updateResponse->json('data.cover_version');
        $book = Book::where('public_token', $bookToken)->firstOrFail();

        expect($updateResponse->json('data.cover_url'))->toBe("/api/public/covers/{$bookToken}")
            ->and($coverVersion)->toBeString()->not->toBe('')
            ->and($coverVersion)->not->toBe($previousVersion)
            ->and($book->cover_image)->toMatch("/^covers\/[0-9a-f\-]{36}\.{$ext}$/")
            ->and(Storage::disk('local')->exists($book->cover_image))->toBeTrue();

        $previousVersion = $coverVersion;
    }
});

test('upload_rejects_disallowed_formats_such_as_svg_with_clear_allowed_formats_message', function () {
    Storage::fake('local');

    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'SVG Reject Author', 'svg-reject');
    $token = $author->createToken('test')->plainTextToken;
    $genre = ensureAuthorBooksTestGenre();

    $svgUpload = UploadedFile::fake()->createWithContent(
        'cover.svg',
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
    );

    $response = $this->withToken($token)->post('/api/author/books', [
        'title' => 'Disallowed Format Book',
        'description' => 'Trying to upload an SVG file as cover artwork.',
        'genre_id' => $genre->id,
        'price' => '12.00',
        'cover_image' => $svgUpload,
    ], ['Accept' => 'application/json']);

    $response->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['cover_image']])
        ->assertJson(['success' => false]);

    $coverError = (string) $response->json('errors.cover_image.0');
    expect($coverError)->toContain('JPG')
        ->and($coverError)->toContain('PNG')
        ->and($coverError)->toContain('WebP')
        ->and($coverError)->toContain('GIF')
        ->and($coverError)->toContain('BMP')
        ->and($coverError)->toContain('AVIF')
        ->and(Storage::disk('local')->allFiles('covers'))->toBeEmpty();
});

test('author book creation and update require valid active genre and allow keeping deactivated own genre', function () {
    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Genre Validation Author', 'genre-val');
    $token = $author->createToken('test')->plainTextToken;

    $activeRomance = ensureAuthorBooksTestGenre('romance', 'Romance', true);
    $inactiveGenre = Genre::create([
        'name' => 'Archived Niche '.uniqid(),
        'slug' => 'archived-niche-'.uniqid(),
        'active' => false,
    ]);
    $otherInactiveGenre = Genre::create([
        'name' => 'Another Archived '.uniqid(),
        'slug' => 'another-archived-'.uniqid(),
        'active' => false,
    ]);

    // Missing genre_id on store -> 422
    $this->withToken($token)->postJson('/api/author/books', [
        'title' => 'Missing Genre Book',
        'description' => 'Description with enough characters.',
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    // Inactive genre_id on store -> 422
    $this->withToken($token)->postJson('/api/author/books', [
        'title' => 'Inactive Genre Book',
        'description' => 'Description with enough characters.',
        'genre_id' => $inactiveGenre->id,
        'price' => '0.00',
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    // Non-existent genre_id on store -> 422
    $this->withToken($token)->postJson('/api/author/books', [
        'title' => 'Nonexistent Genre Book',
        'description' => 'Description with enough characters.',
        'genre_id' => 99999999,
        'price' => '0.00',
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    // Valid $0.00 book with active genre succeeds and BookResource includes genre
    $createRes = $this->withToken($token)->postJson('/api/author/books', [
        'title' => 'Free Romance Hit',
        'description' => 'A free romance novel with a valid genre.',
        'genre_id' => $activeRomance->id,
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $createRes->assertCreated()
        ->assertJson([
            'success' => true,
            'data' => [
                'price' => '0.00',
                'genre_id' => $activeRomance->id,
                'genre' => [
                    'id' => $activeRomance->id,
                    'name' => $activeRomance->name,
                    'slug' => $activeRomance->slug,
                ],
                'promotion_lock' => null,
            ],
        ]);

    $bookToken = $createRes->json('data.public_token');

    // Missing genre_id on update -> 422
    $this->withToken($token)->putJson("/api/author/books/{$bookToken}", [
        'title' => 'Missing Genre On Update',
        'description' => 'Description with enough characters.',
        'price' => '0.00',
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    // Deactivate a book's current genre: author can keep it, cannot switch to a different inactive genre
    $deactivatedOwnGenre = Genre::create([
        'name' => 'Soon Deactivated '.uniqid(),
        'slug' => 'soon-deactivated-'.uniqid(),
        'active' => true,
    ]);

    $legacyBook = createAuthorBooksTestBook($author, [
        'genre_id' => $deactivatedOwnGenre->id,
        'price' => '9.99',
    ]);
    $deactivatedOwnGenre->update(['active' => false]);

    $this->withToken($token)->putJson("/api/author/books/{$legacyBook->public_token}", [
        'title' => 'Kept Deactivated Genre',
        'description' => 'Updating title while keeping previously assigned deactivated genre.',
        'genre_id' => $deactivatedOwnGenre->id,
        'price' => '9.99',
        'status' => Book::STATUS_PUBLISHED,
    ])->assertOk()
        ->assertJsonPath('data.genre_id', $deactivatedOwnGenre->id);

    $this->withToken($token)->putJson("/api/author/books/{$legacyBook->public_token}", [
        'title' => 'Switch To Other Inactive',
        'description' => 'Attempting to switch to a different inactive genre.',
        'genre_id' => $otherInactiveGenre->id,
        'price' => '9.99',
        'status' => Book::STATUS_PUBLISHED,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);
});

test('author book updates enforce edit locks while paid or live pending promotions exist', function () {
    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Lock Author', 'book-edit-lock');
    $token = $author->createToken('test')->plainTextToken;
    $today = CarbonImmutable::today();

    $romance = ensureAuthorBooksTestGenre('romance', 'Romance', true);
    $horror = ensureAuthorBooksTestGenre('horror', 'Horror', true);

    $pillowtalk = PromotionPlan::updateOrCreate(
        ['slug' => 'pillowtalkbooks'],
        [
            'name' => 'Pillowtalkbooks',
            'price' => '19.00',
            'duration_days' => 1,
            'description' => 'Romance feature.',
            'active' => true,
            'all_genres' => false,
            'requires_free_book' => false,
            'allowed_weekdays' => null,
            'cooldown_days' => 30,
        ]
    );
    $pillowtalk->genres()->sync([$romance->id]);

    $permaFree = PromotionPlan::updateOrCreate(
        ['slug' => 'perma-free'],
        [
            'name' => 'Perma Free',
            'price' => '15.00',
            'duration_days' => 1,
            'description' => 'Free book Tuesday feature.',
            'active' => true,
            'all_genres' => true,
            'requires_free_book' => true,
            'allowed_weekdays' => [2],
            'cooldown_days' => 30,
        ]
    );
    $permaFree->genres()->sync([]);

    // 1. Live pending Perma Free booking locks price at $0.00 and status at published
    $freeBook = createAuthorBooksTestBook($author, [
        'genre_id' => $romance->id,
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $pendingPermaOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $freeBook->id,
        'plan_id' => $permaFree->id,
        'promotion_date' => $today->next(CarbonImmutable::TUESDAY),
        'promotion_ends_at' => $today->next(CarbonImmutable::TUESDAY)->addDay(),
        'amount' => '15.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_feat_perma_pend_'.uniqid('', true),
        'expires_at' => now()->addMinutes(20),
    ]);

    $this->withToken($token)->putJson("/api/author/books/{$freeBook->public_token}", [
        'title' => 'Attempt Raise Price',
        'description' => 'Trying to raise price while Perma Free is pending.',
        'genre_id' => $romance->id,
        'price' => '5.00',
        'status' => Book::STATUS_PUBLISHED,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['price']]);

    // Paid Perma Free booking also locks price at $0.00 and blocks draft
    $pendingPermaOrder->update([
        'status' => PromotionOrder::STATUS_PAID,
        'paid_at' => now(),
        'expires_at' => null,
    ]);

    $this->withToken($token)->putJson("/api/author/books/{$freeBook->public_token}", [
        'title' => 'Attempt Draft',
        'description' => 'Trying to switch to draft while promotion is paid.',
        'genre_id' => $romance->id,
        'price' => '0.00',
        'status' => Book::STATUS_DRAFT,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['status']]);

    // 2. Active Pillowtalkbooks booking locks genre_id and status, while title/description remain editable
    $romanceBook = createAuthorBooksTestBook($author, [
        'genre_id' => $romance->id,
        'price' => '4.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $romanceBook->id,
        'plan_id' => $pillowtalk->id,
        'promotion_date' => $today,
        'promotion_ends_at' => $today->addDay(),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_feat_pillow_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $this->withToken($token)->putJson("/api/author/books/{$romanceBook->public_token}", [
        'title' => 'Attempt Switch Genre',
        'description' => 'Trying to change genre away from Romance.',
        'genre_id' => $horror->id,
        'price' => '4.99',
        'status' => Book::STATUS_PUBLISHED,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['genre_id']]);

    // Show endpoint includes promotion_lock metadata
    $showRes = $this->withToken($token)->getJson("/api/author/books/{$romanceBook->public_token}")
        ->assertOk();
    expect($showRes->json('data.promotion_lock.locked_fields'))->toContain('status', 'genre_id');

    // Editing title and description while keeping locked fields succeeds
    $this->withToken($token)->putJson("/api/author/books/{$romanceBook->public_token}", [
        'title' => 'Allowed Title Refinement',
        'description' => 'Allowed description refinement while promotion is active.',
        'genre_id' => $romance->id,
        'price' => '6.99',
        'status' => Book::STATUS_PUBLISHED,
    ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Allowed Title Refinement')
        ->assertJsonPath('data.price', '6.99');
});

test('author books list exposes upcoming_promotion_plan and promotion_cooldown without leaking them to public catalog', function () {
    $author = createAuthorBooksTestUser(User::ROLE_AUTHOR, 'Schedule List Author', 'sched-list');
    $token = $author->createToken('test')->plainTextToken;
    $childrens = ensureAuthorBooksTestGenre('childrens', "Children's");

    $momma = PromotionPlan::updateOrCreate(
        ['slug' => 'momma-says-read'],
        [
            'name' => 'Momma Says Read',
            'price' => '25.00',
            'description' => 'Monday childrens package.',
            'duration_days' => 1,
            'active' => true,
            'all_genres' => false,
            'requires_free_book' => false,
            'allowed_weekdays' => [1],
            'cooldown_days' => 30,
        ]
    );
    $momma->genres()->sync([$childrens->id]);

    $scheduledBook = createAuthorBooksTestBook($author, [
        'title' => 'Upcoming Scheduled Title',
        'genre_id' => $childrens->id,
        'price' => '9.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $futureMonday = CarbonImmutable::today()->next(CarbonImmutable::MONDAY);
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $scheduledBook->id,
        'plan_id' => $momma->id,
        'promotion_date' => $futureMonday,
        'promotion_ends_at' => $futureMonday->addDay(),
        'amount' => '25.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_sched_list_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $authorIndexRes = $this->withToken($token)->getJson('/api/author/books')->assertOk();
    $item = collect($authorIndexRes->json('data'))->firstWhere('public_token', $scheduledBook->public_token);

    expect($item)->not->toBeNull()
        ->and($item['genre']['name'])->toBe("Children's")
        ->and($item['is_featured'])->toBeFalse()
        ->and($item['upcoming_promotion_plan']['name'])->toBe('Momma Says Read')
        ->and($item['upcoming_promotion_plan']['promotion_date'])->toBe($futureMonday->toDateString())
        ->and($item['promotion_cooldown']['blocked'])->toBeTrue()
        ->and($item['promotion_cooldown']['status'])->toBe('scheduled')
        ->and($item['promotion_cooldown']['next_eligible_date'])->toBe($futureMonday->addDays(30)->toDateString());

    $publicRes = $this->getJson("/api/public/books/{$scheduledBook->public_token}")->assertOk();
    expect($publicRes->json('data.genre.name'))->toBe("Children's")
        ->and($publicRes->json('data'))->not->toHaveKey('promotion_cooldown')
        ->and($publicRes->json('data'))->not->toHaveKey('promotion_lock')
        ->and($publicRes->json('data'))->not->toHaveKey('upcoming_promotion_plan');
});
