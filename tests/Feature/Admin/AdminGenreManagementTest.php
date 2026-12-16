<?php

use App\Models\AdminActionLog;
use App\Models\Book;
use App\Models\Genre;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\PublicCatalogCache;
use Illuminate\Support\Facades\Hash;

function createGenreTestUser(string $role = User::ROLE_AUTHOR, string $prefix = 'genre-test'): User
{
    $user = new User([
        'name' => ucfirst($role).' User',
        'email' => $prefix.'-'.uniqid('', true).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $user->role = $role;
    $user->save();

    return $user;
}

test('guests receive 401 and authors receive 403 on admin genre routes', function () {
    $author = createGenreTestUser(User::ROLE_AUTHOR, 'genre-author');

    $genre = Genre::create([
        'name' => 'Test Guard Genre '.uniqid(),
        'slug' => 'test-guard-genre-'.uniqid(),
        'active' => true,
    ]);

    // Guests receive 401
    $this->getJson('/api/admin/genres')->assertStatus(401);
    $this->postJson('/api/admin/genres', ['name' => 'New Genre'])->assertStatus(401);
    $this->patchJson("/api/admin/genres/{$genre->id}", ['active' => false])->assertStatus(401);
    $this->deleteJson("/api/admin/genres/{$genre->id}")->assertStatus(401);
    $this->getJson('/api/author/genres')->assertStatus(401);

    // Author receives 403 on all /api/admin/genres* routes
    $authorToken = $author->createToken('test')->plainTextToken;

    $this->withToken($authorToken)->getJson('/api/admin/genres')->assertStatus(403);
    $this->withToken($authorToken)->postJson('/api/admin/genres', ['name' => 'Author Blocked'])->assertStatus(403);
    $this->withToken($authorToken)->patchJson("/api/admin/genres/{$genre->id}", ['active' => false])->assertStatus(403);
    $this->withToken($authorToken)->deleteJson("/api/admin/genres/{$genre->id}")->assertStatus(403);
});

test('admins receive 403 on author genre route', function () {
    $admin = createGenreTestUser(User::ROLE_ADMIN, 'genre-admin');
    $adminToken = $admin->createToken('test')->plainTextToken;

    $this->withToken($adminToken)->getJson('/api/author/genres')->assertStatus(403);
});

test('admin can list all genres sorted by name with books_count', function () {
    $admin = createGenreTestUser(User::ROLE_ADMIN, 'genre-list-admin');
    $author = createGenreTestUser(User::ROLE_AUTHOR, 'genre-list-author');

    $inactiveGenre = Genre::create([
        'name' => 'AAA Archived Genre',
        'slug' => 'aaa-archived-genre-'.uniqid(),
        'active' => false,
    ]);

    $countedGenre = Genre::create([
        'name' => 'ZZZ Counted Genre',
        'slug' => 'zzz-counted-genre-'.uniqid(),
        'active' => true,
    ]);

    Book::create([
        'user_id' => $author->id,
        'genre_id' => $countedGenre->id,
        'title' => 'Genre Count Book One',
        'description' => 'Book assigned to counted genre for admin listing test.',
        'price' => '9.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $adminToken = $admin->createToken('test')->plainTextToken;

    $response = $this->withToken($adminToken)->getJson('/api/admin/genres');

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
            'meta' => null,
        ])
        ->assertJsonStructure([
            'success',
            'data' => [
                '*' => ['id', 'name', 'slug', 'active', 'books_count', 'created_at'],
            ],
            'error',
            'meta',
        ]);

    $items = collect($response->json('data'));
    $names = $items->pluck('name')->all();
    $expectedNames = $items->pluck('name')->sort()->values()->all();
    expect($names)->toBe($expectedNames);

    $archivedItem = $items->firstWhere('id', $inactiveGenre->id);
    $countedItem = $items->firstWhere('id', $countedGenre->id);

    expect($archivedItem)->not->toBeNull()
        ->and($archivedItem['active'])->toBeFalse()
        ->and($archivedItem['books_count'])->toBe(0)
        ->and($countedItem)->not->toBeNull()
        ->and($countedItem['active'])->toBeTrue()
        ->and($countedItem['books_count'])->toBe(1);
});

test('admin can create a genre with HTML stripped, cache invalidated, and audit log recorded', function () {
    $admin = createGenreTestUser(User::ROLE_ADMIN, 'genre-create-admin');
    $adminToken = $admin->createToken('test')->plainTextToken;

    $initialCacheVersion = PublicCatalogCache::version();

    $response = $this->withToken($adminToken)->postJson('/api/admin/genres', [
        'name' => '  <b>Urban Fantasy</b>  ',
    ]);

    $response->assertStatus(201)
        ->assertJson([
            'success' => true,
            'data' => [
                'name' => 'Urban Fantasy',
                'slug' => 'urban-fantasy',
                'active' => true,
            ],
            'error' => null,
            'meta' => null,
        ]);

    $createdId = $response->json('data.id');

    $this->assertDatabaseHas('genres', [
        'id' => $createdId,
        'name' => 'Urban Fantasy',
        'slug' => 'urban-fantasy',
        'active' => true,
    ]);

    expect(PublicCatalogCache::version())->toBeGreaterThan($initialCacheVersion);

    $log = AdminActionLog::query()
        ->where('action', 'genre.created')
        ->where('target_type', Genre::class)
        ->where('target_id', $createdId)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->admin_id)->toBe($admin->id);
});

test('admin genre creation rejects duplicate, case, HTML, punctuation-slug, and empty payloads with 422', function (string $payloadName) {
    $admin = createGenreTestUser(User::ROLE_ADMIN, 'genre-dup-admin');
    $adminToken = $admin->createToken('test')->plainTextToken;

    // Ensure baseline genres exist for collision checks even if tested in isolation
    Genre::firstOrCreate(
        ['slug' => 'romance'],
        ['name' => 'Romance', 'active' => true]
    );
    Genre::firstOrCreate(
        ['slug' => 'sci-fi'],
        ['name' => 'Sci-Fi', 'active' => true]
    );

    $response = $this->withToken($adminToken)->postJson('/api/admin/genres', [
        'name' => $payloadName,
    ]);

    $response->assertStatus(422)
        ->assertJson([
            'success' => false,
            'data' => null,
        ]);
})->with([
    'exact duplicate' => ['Romance'],
    'lowercase duplicate' => ['romance'],
    'html-wrapped duplicate' => ['<b>Romance</b>'],
    'punctuation slug collision' => ['Sci Fi'],
    'html-only empty' => ['<b></b>'],
    'whitespace only' => ['   '],
    'punctuation only' => ['!!!'],
]);

test('admin can rename genre keeping slug immutable, toggle active, invalidate cache, and record audit log', function () {
    $admin = createGenreTestUser(User::ROLE_ADMIN, 'genre-update-admin');
    $adminToken = $admin->createToken('test')->plainTextToken;

    $genre = Genre::create([
        'name' => 'Cozy Mystery',
        'slug' => 'cozy-mystery',
        'active' => true,
    ]);

    $initialCacheVersion = PublicCatalogCache::version();

    $response = $this->withToken($adminToken)->patchJson("/api/admin/genres/{$genre->id}", [
        'name' => '  <i>Amateur Sleuth Mystery</i>  ',
        'active' => false,
    ]);

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'id' => $genre->id,
                'name' => 'Amateur Sleuth Mystery',
                'slug' => 'cozy-mystery',
                'active' => false,
            ],
            'error' => null,
            'meta' => null,
        ]);

    $genre->refresh();
    expect($genre->name)->toBe('Amateur Sleuth Mystery')
        ->and($genre->slug)->toBe('cozy-mystery')
        ->and($genre->active)->toBeFalse()
        ->and(PublicCatalogCache::version())->toBeGreaterThan($initialCacheVersion);

    $log = AdminActionLog::query()
        ->where('action', 'genre.updated')
        ->where('target_type', Genre::class)
        ->where('target_id', $genre->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->admin_id)->toBe($admin->id);
});

test('admin genre update rejects duplicate or empty names with 422 while allowing self-same name', function () {
    $admin = createGenreTestUser(User::ROLE_ADMIN, 'genre-update-val-admin');
    $adminToken = $admin->createToken('test')->plainTextToken;

    $existing = Genre::firstOrCreate(
        ['slug' => 'romance'],
        ['name' => 'Romance', 'active' => true]
    );

    $target = Genre::create([
        'name' => 'Speculative Fiction',
        'slug' => 'speculative-fiction',
        'active' => true,
    ]);

    // Colliding with existing genre
    $this->withToken($adminToken)->patchJson("/api/admin/genres/{$target->id}", [
        'name' => '<b>romance</b>',
    ])->assertStatus(422);

    // Empty HTML-only name
    $this->withToken($adminToken)->patchJson("/api/admin/genres/{$target->id}", [
        'name' => '<span></span>',
    ])->assertStatus(422);

    // Updating only active without name succeeds
    $this->withToken($adminToken)->patchJson("/api/admin/genres/{$target->id}", [
        'active' => false,
    ])->assertOk()
        ->assertJsonPath('data.name', 'Speculative Fiction')
        ->assertJsonPath('data.active', false);

    // Updating keeping same name succeeds
    $this->withToken($adminToken)->patchJson("/api/admin/genres/{$existing->id}", [
        'name' => 'Romance',
    ])->assertOk();
});

test('admin cannot delete a genre referenced by books or promotion plans and receives 409', function () {
    $admin = createGenreTestUser(User::ROLE_ADMIN, 'genre-del-guard-admin');
    $author = createGenreTestUser(User::ROLE_AUTHOR, 'genre-del-guard-author');
    $adminToken = $admin->createToken('test')->plainTextToken;

    $genreWithBook = Genre::create([
        'name' => 'Book Protected Genre',
        'slug' => 'book-protected-genre-'.uniqid(),
        'active' => true,
    ]);

    Book::create([
        'user_id' => $author->id,
        'genre_id' => $genreWithBook->id,
        'title' => 'Book Blocking Genre Delete',
        'description' => 'Book referencing genre to test 409 delete guard.',
        'price' => '14.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $this->withToken($adminToken)
        ->deleteJson("/api/admin/genres/{$genreWithBook->id}")
        ->assertStatus(409)
        ->assertJson([
            'success' => false,
            'data' => null,
        ]);

    $this->assertDatabaseHas('genres', ['id' => $genreWithBook->id]);

    $genreWithPlan = Genre::create([
        'name' => 'Plan Protected Genre',
        'slug' => 'plan-protected-genre-'.uniqid(),
        'active' => true,
    ]);

    $plan = PromotionPlan::create([
        'name' => 'Genre Bound Plan '.uniqid(),
        'slug' => 'genre-bound-plan-'.uniqid(),
        'price' => '25.00',
        'description' => 'Plan linked to a genre.',
        'duration_days' => 3,
        'active' => true,
        'all_genres' => false,
        'requires_free_book' => false,
        'cooldown_days' => 14,
    ]);
    $plan->genres()->attach($genreWithPlan->id);

    $this->withToken($adminToken)
        ->deleteJson("/api/admin/genres/{$genreWithPlan->id}")
        ->assertStatus(409)
        ->assertJson([
            'success' => false,
            'data' => null,
        ]);

    $this->assertDatabaseHas('genres', ['id' => $genreWithPlan->id]);
});

test('admin can delete an unused genre, invalidate cache, and record audit log', function () {
    $admin = createGenreTestUser(User::ROLE_ADMIN, 'genre-del-ok-admin');
    $adminToken = $admin->createToken('test')->plainTextToken;

    $unusedGenre = Genre::create([
        'name' => 'Unused Ephemeral Genre',
        'slug' => 'unused-ephemeral-genre-'.uniqid(),
        'active' => true,
    ]);

    $initialCacheVersion = PublicCatalogCache::version();

    $response = $this->withToken($adminToken)
        ->deleteJson("/api/admin/genres/{$unusedGenre->id}");

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
            'meta' => null,
        ]);

    $this->assertDatabaseMissing('genres', ['id' => $unusedGenre->id]);
    expect(PublicCatalogCache::version())->toBeGreaterThan($initialCacheVersion);

    $log = AdminActionLog::query()
        ->where('action', 'genre.deleted')
        ->where('target_type', Genre::class)
        ->where('target_id', $unusedGenre->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->admin_id)->toBe($admin->id);
});

test('author genre listing returns only active genres ordered by name', function () {
    $author = createGenreTestUser(User::ROLE_AUTHOR, 'genre-author-list');
    $authorToken = $author->createToken('test')->plainTextToken;

    $activeGenre = Genre::create([
        'name' => 'AAA Active Author Genre',
        'slug' => 'aaa-active-author-genre-'.uniqid(),
        'active' => true,
    ]);

    $inactiveGenre = Genre::create([
        'name' => 'BBB Inactive Author Genre',
        'slug' => 'bbb-inactive-author-genre-'.uniqid(),
        'active' => false,
    ]);

    $response = $this->withToken($authorToken)->getJson('/api/author/genres');

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
            'meta' => null,
        ])
        ->assertJsonStructure([
            'success',
            'data' => [
                '*' => ['id', 'name', 'slug', 'active', 'created_at'],
            ],
            'error',
            'meta',
        ]);

    $items = collect($response->json('data'));

    expect($items->pluck('id'))->toContain($activeGenre->id)
        ->and($items->pluck('id'))->not->toContain($inactiveGenre->id)
        ->and($items->every(fn (array $item): bool => $item['active'] === true))->toBeTrue()
        ->and(array_key_exists('books_count', $items->first()))->toBeFalse();

    $names = $items->pluck('name')->all();
    $sortedNames = $items->pluck('name')->sort()->values()->all();
    expect($names)->toBe($sortedNames);
});

test('admin genre listing supports optional server-side pagination when page or per_page is supplied', function () {
    $admin = createGenreTestUser(User::ROLE_ADMIN, 'genre-paginated-admin');
    $adminToken = $admin->createToken('test')->plainTextToken;

    for ($i = 1; $i <= 15; $i++) {
        Genre::create([
            'name' => sprintf('Paginated Genre %02d %s', $i, uniqid()),
            'slug' => sprintf('paginated-genre-%02d-%s', $i, uniqid()),
            'active' => true,
        ]);
    }

    $page1 = $this->withToken($adminToken)->getJson('/api/admin/genres?page=1&per_page=10');
    $page1->assertOk()
        ->assertJsonStructure([
            'success',
            'data',
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            'error',
        ]);

    expect($page1->json('meta.current_page'))->toBe(1)
        ->and($page1->json('meta.per_page'))->toBe(10)
        ->and($page1->json('meta.total'))->toBeGreaterThanOrEqual(15)
        ->and($page1->json('meta.last_page'))->toBeGreaterThanOrEqual(2)
        ->and(count($page1->json('data')))->toBe(10);

    $page2 = $this->withToken($adminToken)->getJson('/api/admin/genres?page=2&per_page=10');
    $page2->assertOk();

    expect($page2->json('meta.current_page'))->toBe(2)
        ->and(count($page2->json('data')))->toBeGreaterThanOrEqual(5);

    $ids1 = collect($page1->json('data'))->pluck('id')->all();
    $ids2 = collect($page2->json('data'))->pluck('id')->all();
    expect(array_intersect($ids1, $ids2))->toBeEmpty();
});
