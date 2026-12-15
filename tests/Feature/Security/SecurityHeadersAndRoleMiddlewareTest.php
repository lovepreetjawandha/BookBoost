<?php

use App\Models\Book;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

function createSecurityTestUser(string $role): User
{
    $user = new User([
        'name' => ucfirst($role).' Security User',
        'email' => $role.'-'.uniqid('', true).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $user->role = $role;
    $user->save();

    return $user;
}

test('api responses include required security headers', function () {
    Route::middleware('api')->get('/api/_test/security-headers', function () {
        return ApiResponse::successResponse(['ok' => true]);
    });

    $response = $this->getJson('/api/_test/security-headers');

    $response->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

    $csp = $response->headers->get('Content-Security-Policy');
    expect($csp)->not->toBeNull()
        ->toContain("default-src 'self'")
        ->toContain('https://js.stripe.com')
        ->toContain('https://api.stripe.com');
});

test('unauthenticated requests to protected role route return 401 json envelope with security headers', function () {
    Route::middleware(['api', 'auth:sanctum', 'role:admin'])->get('/api/_test/admin-only', function () {
        return ApiResponse::successResponse(['secret' => true]);
    });

    $response = $this->getJson('/api/_test/admin-only');

    $response->assertStatus(401)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertJsonStructure(['success', 'data', 'error', 'meta'])
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    expect($response->json('error'))->toBeString()->not->toBeEmpty();
});

test('role middleware alone rejects unauthenticated user with 401 json envelope', function () {
    Route::middleware(['api', 'role:admin'])->get('/api/_test/role-without-sanctum', function () {
        return ApiResponse::successResponse(['ok' => true]);
    });

    $response = $this->getJson('/api/_test/role-without-sanctum');

    $response->assertStatus(401)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);
});

test('wrong role returns 403 json envelope and matching role succeeds', function () {
    Route::middleware(['api', 'auth:sanctum', 'role:admin'])->get('/api/_test/admin-check', function () {
        return ApiResponse::successResponse(['admin' => true]);
    });

    Route::middleware(['api', 'auth:sanctum', 'role:admin,author'])->get('/api/_test/shared-check', function () {
        return ApiResponse::successResponse(['shared' => true]);
    });

    $author = createSecurityTestUser(User::ROLE_AUTHOR);
    $admin = createSecurityTestUser(User::ROLE_ADMIN);

    Sanctum::actingAs($author);
    $this->getJson('/api/_test/admin-check')
        ->assertStatus(403)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    $this->getJson('/api/_test/shared-check')
        ->assertOk()
        ->assertJson([
            'success' => true,
            'data' => ['shared' => true],
            'error' => null,
            'meta' => null,
        ]);

    Sanctum::actingAs($admin);
    $this->getJson('/api/_test/admin-check')
        ->assertOk()
        ->assertJson([
            'success' => true,
            'data' => ['admin' => true],
            'error' => null,
            'meta' => null,
        ]);
});

test('api exceptions render clean 403, 404, and 422 json envelopes', function () {
    Route::middleware('api')->get('/api/_test/authorize-fail', function () {
        Gate::define('test-denied-ability', fn (?User $user = null) => false);
        Gate::authorize('test-denied-ability');
    });

    Route::middleware('api')->post('/api/_test/validate-fail', function (Request $request) {
        $request->validate([
            'email' => ['required', 'email'],
        ]);
    });

    $this->getJson('/api/_test/authorize-fail')
        ->assertStatus(403)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    $this->getJson('/api/_test/does-not-exist-anywhere')
        ->assertStatus(404)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    $validationResponse = $this->postJson('/api/_test/validate-fail', ['email' => 'not-an-email']);

    $validationResponse->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['email']])
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);
});

test('rate limiters enforce auth (20/min), public-forms (15/min), and checkout (15/min) and render 429 envelope', function () {
    Route::middleware(['api', 'throttle:auth'])->post('/api/_test/rate-auth', fn () => ApiResponse::successResponse(['ok' => true]));
    Route::middleware(['api', 'throttle:public-forms'])->post('/api/_test/rate-forms', fn () => ApiResponse::successResponse(['ok' => true]));
    Route::middleware(['api', 'throttle:checkout'])->post('/api/_test/rate-checkout', fn () => ApiResponse::successResponse(['ok' => true]));

    for ($i = 0; $i < 20; $i++) {
        $this->postJson('/api/_test/rate-auth')->assertOk();
    }
    $this->postJson('/api/_test/rate-auth')
        ->assertStatus(429)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    for ($i = 0; $i < 15; $i++) {
        $this->postJson('/api/_test/rate-forms')->assertOk();
    }
    $this->postJson('/api/_test/rate-forms')
        ->assertStatus(429)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    for ($i = 0; $i < 15; $i++) {
        $this->postJson('/api/_test/rate-checkout')->assertOk();
    }
    $this->postJson('/api/_test/rate-checkout')
        ->assertStatus(429)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);
});

test('cors configuration restricts allowed origins to configured frontend url', function () {
    expect(config('cors.allowed_origins'))
        ->toBeArray()
        ->not->toContain('*')
        ->toContain(env('FRONTEND_URL', 'http://127.0.0.1:8000'));

    Route::middleware('api')->get('/api/_test/cors-check', fn () => ApiResponse::successResponse(['ok' => true]));

    $allowedOrigin = config('cors.allowed_origins')[0];

    $this->getJson('/api/_test/cors-check', ['Origin' => $allowedOrigin])
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', $allowedOrigin);

    $disallowedResponse = $this->getJson('/api/_test/cors-check', ['Origin' => 'https://evil.example.com']);
    $disallowedResponse->assertOk();
    expect($disallowedResponse->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('https://evil.example.com')
        ->not->toBe('*')
        ->toBe($allowedOrigin);
});

test('api response helper builds standard success and error envelopes', function () {
    $success = ApiResponse::successResponse(['id' => 42], ['total' => 1], 201);
    expect($success->getStatusCode())->toBe(201)
        ->and($success->getData(true))->toBe([
            'success' => true,
            'data' => ['id' => 42],
            'error' => null,
            'meta' => ['total' => 1],
        ]);

    $errorWithoutDetails = ApiResponse::errorResponse('Something failed', 400);
    expect($errorWithoutDetails->getStatusCode())->toBe(400)
        ->and($errorWithoutDetails->getData(true))->toBe([
            'success' => false,
            'data' => null,
            'error' => 'Something failed',
            'meta' => null,
        ]);

    $errorWithDetails = ApiResponse::errorResponse('Validation failed', 422, ['title' => ['Required']]);
    expect($errorWithDetails->getStatusCode())->toBe(422)
        ->and($errorWithDetails->getData(true))->toBe([
            'success' => false,
            'data' => null,
            'error' => 'Validation failed',
            'meta' => null,
            'errors' => ['title' => ['Required']],
        ]);
});

test('production csp omits unsafe-inline and vite dev origins from script-src', function () {
    Route::middleware('api')->get('/api/_test/security-headers-prod', function () {
        return ApiResponse::successResponse(['ok' => true]);
    });

    $originalEnv = $this->app['env'];
    $this->app['env'] = 'production';

    try {
        $response = $this->getJson('/api/_test/security-headers-prod')->assertOk();
    } finally {
        $this->app['env'] = $originalEnv;
    }

    $csp = (string) $response->headers->get('Content-Security-Policy');
    expect($csp)->toMatch("/script-src 'self' https:\\/\\/js\\.stripe\\.com(?:;|$)/")
        ->and($csp)->not->toContain('127.0.0.1:5173')
        ->and($csp)->not->toContain('localhost:5173');
});

test('unexpected throwable on api route renders 500 json envelope and unused api user route is removed', function () {
    $user = createSecurityTestUser(User::ROLE_AUTHOR);
    Sanctum::actingAs($user);

    $this->getJson('/api/user')
        ->assertStatus(404)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    Route::middleware('api')->get('/api/_test/throw-error', function (): void {
        throw new RuntimeException('Sensitive internal failure');
    });

    $originalDebug = config('app.debug');

    try {
        config()->set('app.debug', false);
        $prodError = $this->getJson('/api/_test/throw-error');
        $prodError->assertStatus(500)
            ->assertExactJson([
                'success' => false,
                'data' => null,
                'error' => 'Internal server error.',
                'meta' => null,
            ]);

        config()->set('app.debug', true);
        $debugError = $this->getJson('/api/_test/throw-error');
        $debugError->assertStatus(500)
            ->assertExactJson([
                'success' => false,
                'data' => null,
                'error' => 'Sensitive internal failure',
                'meta' => null,
            ]);
    } finally {
        config()->set('app.debug', $originalDebug);
    }
});

test('api exception responses never expose framework, model, or route internals', function () {
    $owner = createSecurityTestUser(User::ROLE_AUTHOR);
    $otherAuthor = createSecurityTestUser(User::ROLE_AUTHOR);
    $book = Book::create([
        'user_id' => $owner->id,
        'title' => 'Private Draft Book',
        'description' => 'Book used to verify sanitized exception responses.',
        'price' => '12.00',
        'status' => Book::STATUS_DRAFT,
    ]);

    // 1. Missing model ID (404) must not expose App\Models\Book or "No query results"
    $missingBook = $this->getJson('/api/public/books/999999999');
    $missingBook->assertStatus(404)
        ->assertExactJson([
            'success' => false,
            'data' => null,
            'error' => 'Resource not found.',
            'meta' => null,
        ]);

    // 2. Non-existent route (404) must not expose Laravel route message
    $missingRoute = $this->getJson('/api/nonexistent-endpoint-check');
    $missingRoute->assertStatus(404)
        ->assertExactJson([
            'success' => false,
            'data' => null,
            'error' => 'Resource not found.',
            'meta' => null,
        ]);

    // 3. Method not allowed (405) must not expose route path or Supported methods
    $wrongMethod = $this->postJson("/api/public/books/{$book->public_token}");
    $wrongMethod->assertStatus(405)
        ->assertExactJson([
            'success' => false,
            'data' => null,
            'error' => 'Method not allowed.',
            'meta' => null,
        ]);

    // 4. Cross-author policy denial (403) returns friendly permission message
    Sanctum::actingAs($otherAuthor);
    $forbidden = $this->getJson("/api/author/books/{$book->public_token}");
    $forbidden->assertStatus(403)
        ->assertExactJson([
            'success' => false,
            'data' => null,
            'error' => 'You do not have permission to perform this action.',
            'meta' => null,
        ]);

    // 5. Rate limit (429) returns friendly message instead of "Too Many Attempts."
    Route::middleware(['api', 'throttle:checkout'])->post('/api/_test/rate-friendly-429', fn () => ApiResponse::successResponse(['ok' => true]));
    for ($i = 0; $i < 15; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.205.1.10'])
            ->postJson('/api/_test/rate-friendly-429')
            ->assertOk();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '10.205.1.10'])
        ->postJson('/api/_test/rate-friendly-429')
        ->assertStatus(429)
        ->assertExactJson([
            'success' => false,
            'data' => null,
            'error' => 'Too many requests. Please slow down and try again shortly.',
            'meta' => null,
        ]);
});

test('reverse proxy https headers generate https asset urls without mixed content', function () {
    $response = $this->withHeaders([
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'proxy-preview.trycloudflare.com',
        'X-Forwarded-Port' => '443',
    ])->get('/');

    $response->assertOk();
    $html = $response->getContent();

    expect($html)->toContain('https://proxy-preview.trycloudflare.com/build/assets/')
        ->and($html)->not->toContain('http://proxy-preview.trycloudflare.com/build/assets/');
});
