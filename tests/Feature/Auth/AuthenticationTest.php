<?php

use App\Models\Book;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

test('author_can_register_and_role_escalation_is_blocked', function () {
    $email = 'author-'.uniqid('', true).'@bookboost.test';

    $response = $this->postJson('/api/auth/register', [
        'name' => 'Jane Author',
        'email' => $email,
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'role' => User::ROLE_ADMIN,
    ]);

    $response->assertCreated()
        ->assertJsonStructure([
            'success',
            'data' => [
                'user' => ['id', 'name', 'email', 'role', 'created_at'],
                'token',
            ],
            'error',
            'meta',
        ])
        ->assertJson([
            'success' => true,
            'data' => [
                'user' => [
                    'name' => 'Jane Author',
                    'email' => $email,
                    'role' => User::ROLE_AUTHOR,
                ],
            ],
            'error' => null,
            'meta' => null,
        ]);

    expect($response->json('data.token'))->toBeString()->not->toBeEmpty();

    $user = User::whereEmail($email)->first();

    expect($user)->not->toBeNull()
        ->and($user->role)->toBe(User::ROLE_AUTHOR)
        ->and(Hash::check('Password123!', $user->password))->toBeTrue();
});

test('register_strips_html_tags_from_name_and_rejects_tag_only_names', function () {
    $email = 'xss-name-'.uniqid('', true).'@bookboost.test';

    $response = $this->postJson('/api/auth/register', [
        'name' => '<script>alert(1)</script>Jane <b>Author</b>',
        'email' => $email,
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.user.name', 'alert(1)Jane Author');

    $this->postJson('/api/auth/register', [
        'name' => '<script></script>',
        'email' => 'tag-only-'.uniqid('', true).'@bookboost.test',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['name']]);
});

test('user_can_login_and_fetch_profile', function () {
    $email = 'login-'.uniqid('', true).'@bookboost.test';

    $user = new User([
        'name' => 'Alex Writer',
        'email' => $email,
        'password' => 'SecretPass123!',
    ]);
    $user->role = User::ROLE_AUTHOR;
    $user->save();

    $loginResponse = $this->postJson('/api/auth/login', [
        'email' => $email,
        'password' => 'SecretPass123!',
    ]);

    $loginResponse->assertOk()
        ->assertJsonStructure([
            'success',
            'data' => [
                'user' => ['id', 'name', 'email', 'role', 'created_at'],
                'token',
            ],
            'error',
            'meta',
        ])
        ->assertJson([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => 'Alex Writer',
                    'email' => $email,
                    'role' => User::ROLE_AUTHOR,
                ],
            ],
            'error' => null,
            'meta' => null,
        ]);

    $token = $loginResponse->json('data.token');
    expect($token)->toBeString()->not->toBeEmpty();

    app('auth')->forgetGuards();

    $meResponse = $this->withToken($token)->getJson('/api/auth/me');

    $meResponse->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => 'Alex Writer',
                    'email' => $email,
                    'role' => User::ROLE_AUTHOR,
                ],
            ],
            'error' => null,
            'meta' => null,
        ]);
});

test('invalid_login_returns_401', function () {
    $email = 'invalid-'.uniqid('', true).'@bookboost.test';

    $user = new User([
        'name' => 'Sam Author',
        'email' => $email,
        'password' => 'CorrectPassword123!',
    ]);
    $user->role = User::ROLE_AUTHOR;
    $user->save();

    $wrongPasswordResponse = $this->postJson('/api/auth/login', [
        'email' => $email,
        'password' => 'WrongPassword999!',
    ]);

    $wrongPasswordResponse->assertStatus(401)
        ->assertJson([
            'success' => false,
            'data' => null,
            'error' => 'Invalid credentials.',
            'meta' => null,
        ]);

    $unknownEmailResponse = $this->postJson('/api/auth/login', [
        'email' => 'missing-'.uniqid('', true).'@bookboost.test',
        'password' => 'AnyPassword123!',
    ]);

    $unknownEmailResponse->assertStatus(401)
        ->assertJson([
            'success' => false,
            'data' => null,
            'error' => 'Invalid credentials.',
            'meta' => null,
        ]);
});

test('logout_revokes_sanctum_token', function () {
    $email = 'logout-'.uniqid('', true).'@bookboost.test';

    $user = new User([
        'name' => 'Taylor Author',
        'email' => $email,
        'password' => 'LogoutPass123!',
    ]);
    $user->role = User::ROLE_AUTHOR;
    $user->save();

    $token = $user->createToken('spa-auth')->plainTextToken;
    $tokenId = explode('|', $token, 2)[0];

    $this->assertDatabaseHas('personal_access_tokens', [
        'id' => $tokenId,
        'tokenable_id' => $user->id,
        'tokenable_type' => User::class,
    ]);

    $logoutResponse = $this->withToken($token)->postJson('/api/auth/logout');

    $logoutResponse->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
            'meta' => null,
        ]);

    $this->assertDatabaseMissing('personal_access_tokens', [
        'id' => $tokenId,
    ]);

    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/auth/me')
        ->assertStatus(401)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);
});

test('unauthenticated_me_and_logout_return_401', function () {
    $this->getJson('/api/auth/me')
        ->assertStatus(401)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    $this->postJson('/api/auth/logout')
        ->assertStatus(401)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);
});

test('register_validates_duplicate_email_and_password_confirmation', function () {
    $email = 'duplicate-'.uniqid('', true).'@bookboost.test';

    $user = new User([
        'name' => 'Existing Author',
        'email' => $email,
        'password' => 'Password123!',
    ]);
    $user->role = User::ROLE_AUTHOR;
    $user->save();

    $this->postJson('/api/auth/register', [
        'name' => 'Another Author',
        'email' => $email,
        'password' => 'Short',
        'password_confirmation' => 'Mismatch',
    ])
        ->assertStatus(422)
        ->assertJsonStructure([
            'success',
            'data',
            'error',
            'meta',
            'errors' => ['email', 'password'],
        ])
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);
});

test('stateful_spa_login_uses_httponly_session_cookie_without_exposing_token_and_enforces_csrf', function () {
    Storage::fake('local');

    $email = 'spa-login-'.uniqid('', true).'@bookboost.test';
    $user = new User([
        'name' => 'SPA Author',
        'email' => $email,
        'password' => 'SecretPass123!',
    ]);
    $user->role = User::ROLE_AUTHOR;
    $user->save();

    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    Storage::disk('local')->put('covers/draft-spa-cover.png', $pngBytes);

    $draftBook = Book::create([
        'user_id' => $user->id,
        'title' => 'Draft SPA Book',
        'description' => 'Draft description for session cookie cover streaming check.',
        'cover_image' => 'covers/draft-spa-cover.png',
        'price' => '18.50',
        'status' => Book::STATUS_DRAFT,
    ]);

    $originHeaders = ['Origin' => 'http://localhost:5173'];
    $sessionCookieName = config('session.cookie');
    $originalEnv = $this->app['env'];
    $this->app['env'] = 'local';

    try {
        $csrfResponse = $this->get('/sanctum/csrf-cookie', $originHeaders);
        $csrfResponse->assertNoContent();

        $preLoginSessionCookie = $csrfResponse->getCookie($sessionCookieName, false);
        $preLoginSessionId = $csrfResponse->getCookie($sessionCookieName, true)?->getValue();
        $xsrfCookie = $csrfResponse->getCookie('XSRF-TOKEN', false);

        expect($preLoginSessionCookie)->not->toBeNull()
            ->and($preLoginSessionId)->toBeString()->not->toBeEmpty()
            ->and($xsrfCookie)->not->toBeNull();

        $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $preLoginSessionCookie->getValue(),
                'XSRF-TOKEN' => $xsrfCookie->getValue(),
            ])
            ->postJson('/api/auth/login', [
                'email' => $email,
                'password' => 'SecretPass123!',
            ], $originHeaders)
            ->assertStatus(419);

        $loginResponse = $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $preLoginSessionCookie->getValue(),
                'XSRF-TOKEN' => $xsrfCookie->getValue(),
            ])
            ->postJson('/api/auth/login', [
                'email' => $email,
                'password' => 'SecretPass123!',
            ], array_merge($originHeaders, [
                'X-XSRF-TOKEN' => $xsrfCookie->getValue(),
            ]));

        $loginResponse->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'user' => [
                        'id' => $user->id,
                        'email' => $email,
                        'role' => User::ROLE_AUTHOR,
                    ],
                    'token' => null,
                ],
                'error' => null,
                'meta' => null,
            ]);

        expect($loginResponse->json('data.token'))->toBeNull()
            ->and($user->tokens()->count())->toBe(0);

        $authSessionCookie = $loginResponse->getCookie($sessionCookieName, false);
        $authSessionId = $loginResponse->getCookie($sessionCookieName, true)?->getValue();
        $authXsrfValue = $loginResponse->getCookie('XSRF-TOKEN', false)?->getValue() ?? $xsrfCookie->getValue();

        expect($authSessionCookie)->not->toBeNull()
            ->and($authSessionCookie->isHttpOnly())->toBeTrue()
            ->and(strtolower((string) $authSessionCookie->getSameSite()))->toBe('lax')
            ->and($authSessionId)->toBeString()->not->toBeEmpty()
            ->and($authSessionId)->not->toBe($preLoginSessionId);

        app('auth')->forgetGuards();

        $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $authSessionCookie->getValue(),
                'XSRF-TOKEN' => $authXsrfValue,
            ])
            ->getJson('/api/auth/me', $originHeaders)
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'user' => [
                        'id' => $user->id,
                        'email' => $email,
                    ],
                ],
                'error' => null,
                'meta' => null,
            ]);

        app('auth')->forgetGuards();

        $coverResponse = $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $authSessionCookie->getValue(),
                'XSRF-TOKEN' => $authXsrfValue,
            ])
            ->get('/api/public/covers/'.$draftBook->public_token, [
                'Referer' => 'http://localhost:5173/author/books',
            ]);

        $coverResponse->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        app('auth')->forgetGuards();

        $csrfGenre = Genre::updateOrCreate(
            ['slug' => 'romance'],
            ['name' => 'Romance', 'active' => true]
        );

        $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $authSessionCookie->getValue(),
                'XSRF-TOKEN' => $authXsrfValue,
            ])
            ->postJson('/api/author/books', [
                'title' => 'CSRF Blocked Book',
                'description' => 'Should fail without X-XSRF-TOKEN header.',
                'genre_id' => $csrfGenre->id,
                'price' => '19.99',
                'status' => Book::STATUS_DRAFT,
            ], $originHeaders)
            ->assertStatus(419);

        app('auth')->forgetGuards();

        $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $authSessionCookie->getValue(),
                'XSRF-TOKEN' => $authXsrfValue,
            ])
            ->postJson('/api/author/books', [
                'title' => 'CSRF Verified Book',
                'description' => 'Succeeds with valid X-XSRF-TOKEN header and session cookie.',
                'genre_id' => $csrfGenre->id,
                'price' => '19.99',
                'status' => Book::STATUS_DRAFT,
            ], array_merge($originHeaders, [
                'X-XSRF-TOKEN' => $authXsrfValue,
            ]))
            ->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'title' => 'CSRF Verified Book',
                    'status' => Book::STATUS_DRAFT,
                ],
                'error' => null,
                'meta' => null,
            ]);
    } finally {
        $this->app['env'] = $originalEnv;
    }
});

test('stateful_spa_register_establishes_httponly_session_without_token', function () {
    $email = 'spa-register-'.uniqid('', true).'@bookboost.test';
    $originHeaders = ['Origin' => 'http://localhost:5173'];
    $sessionCookieName = config('session.cookie');
    $originalEnv = $this->app['env'];
    $this->app['env'] = 'local';

    try {
        $csrfResponse = $this->get('/sanctum/csrf-cookie', $originHeaders);
        $csrfResponse->assertNoContent();

        $preSessionCookie = $csrfResponse->getCookie($sessionCookieName, false);
        $preSessionId = $csrfResponse->getCookie($sessionCookieName, true)?->getValue();
        $xsrfCookie = $csrfResponse->getCookie('XSRF-TOKEN', false);

        $registerResponse = $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $preSessionCookie->getValue(),
                'XSRF-TOKEN' => $xsrfCookie->getValue(),
            ])
            ->postJson('/api/auth/register', [
                'name' => 'SPA Registered Author',
                'email' => $email,
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => User::ROLE_ADMIN,
            ], array_merge($originHeaders, [
                'X-XSRF-TOKEN' => $xsrfCookie->getValue(),
            ]));

        $registerResponse->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'user' => [
                        'name' => 'SPA Registered Author',
                        'email' => $email,
                        'role' => User::ROLE_AUTHOR,
                    ],
                    'token' => null,
                ],
                'error' => null,
                'meta' => null,
            ]);

        expect($registerResponse->json('data.token'))->toBeNull();

        $authSessionCookie = $registerResponse->getCookie($sessionCookieName, false);
        $authSessionId = $registerResponse->getCookie($sessionCookieName, true)?->getValue();

        expect($authSessionCookie)->not->toBeNull()
            ->and($authSessionCookie->isHttpOnly())->toBeTrue()
            ->and(strtolower((string) $authSessionCookie->getSameSite()))->toBe('lax')
            ->and($authSessionId)->not->toBe($preSessionId);

        app('auth')->forgetGuards();

        $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $authSessionCookie->getValue(),
            ])
            ->getJson('/api/auth/me', $originHeaders)
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'user' => [
                        'email' => $email,
                        'role' => User::ROLE_AUTHOR,
                    ],
                ],
                'error' => null,
                'meta' => null,
            ]);
    } finally {
        $this->app['env'] = $originalEnv;
    }
});

test('stateful_spa_logout_invalidates_session_cookie', function () {
    $email = 'spa-logout-'.uniqid('', true).'@bookboost.test';
    $user = new User([
        'name' => 'SPA Logout Author',
        'email' => $email,
        'password' => 'LogoutPass123!',
    ]);
    $user->role = User::ROLE_AUTHOR;
    $user->save();

    $originHeaders = ['Origin' => 'http://localhost:5173'];
    $sessionCookieName = config('session.cookie');
    $originalEnv = $this->app['env'];
    $this->app['env'] = 'local';

    try {
        $csrfResponse = $this->get('/sanctum/csrf-cookie', $originHeaders);
        $csrfResponse->assertNoContent();

        $preSessionCookie = $csrfResponse->getCookie($sessionCookieName, false);
        $xsrfCookie = $csrfResponse->getCookie('XSRF-TOKEN', false);

        $loginResponse = $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $preSessionCookie->getValue(),
                'XSRF-TOKEN' => $xsrfCookie->getValue(),
            ])
            ->postJson('/api/auth/login', [
                'email' => $email,
                'password' => 'LogoutPass123!',
            ], array_merge($originHeaders, [
                'X-XSRF-TOKEN' => $xsrfCookie->getValue(),
            ]));

        $loginResponse->assertOk();
        expect($loginResponse->json('data.token'))->toBeNull();

        $authSessionCookie = $loginResponse->getCookie($sessionCookieName, false);
        $authXsrfValue = $loginResponse->getCookie('XSRF-TOKEN', false)?->getValue() ?? $xsrfCookie->getValue();

        app('auth')->forgetGuards();

        $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $authSessionCookie->getValue(),
                'XSRF-TOKEN' => $authXsrfValue,
            ])
            ->getJson('/api/auth/me', $originHeaders)
            ->assertOk();

        app('auth')->forgetGuards();

        $logoutResponse = $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $authSessionCookie->getValue(),
                'XSRF-TOKEN' => $authXsrfValue,
            ])
            ->postJson('/api/auth/logout', [], array_merge($originHeaders, [
                'X-XSRF-TOKEN' => $authXsrfValue,
            ]));

        $logoutResponse->assertOk()
            ->assertJson([
                'success' => true,
                'error' => null,
                'meta' => null,
            ]);

        app('auth')->forgetGuards();

        $this->withCredentials()
            ->withUnencryptedCookies([
                $sessionCookieName => $authSessionCookie->getValue(),
            ])
            ->getJson('/api/auth/me', $originHeaders)
            ->assertStatus(401)
            ->assertJson([
                'success' => false,
                'data' => null,
                'meta' => null,
            ]);

        if ($postLogoutSessionCookie = $logoutResponse->getCookie($sessionCookieName, false)) {
            app('auth')->forgetGuards();

            $this->withCredentials()
                ->withUnencryptedCookies([
                    $sessionCookieName => $postLogoutSessionCookie->getValue(),
                ])
                ->getJson('/api/auth/me', $originHeaders)
                ->assertStatus(401);
        }
    } finally {
        $this->app['env'] = $originalEnv;
    }
});

test('stateless_bearer_token_expires_after_configured_sanctum_ttl', function () {
    expect(config('sanctum.expiration'))->toBe(1440);

    $email = 'ttl-'.uniqid('', true).'@bookboost.test';
    $user = new User([
        'name' => 'TTL Author',
        'email' => $email,
        'password' => 'SecretPass123!',
    ]);
    $user->role = User::ROLE_AUTHOR;
    $user->save();

    $loginResponse = $this->postJson('/api/auth/login', [
        'email' => $email,
        'password' => 'SecretPass123!',
    ]);

    $loginResponse->assertOk();
    $token = $loginResponse->json('data.token');
    expect($token)->toBeString()->not->toBeEmpty();

    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/auth/me')->assertOk();

    config(['sanctum.expiration' => 1440]);

    $tokenId = explode('|', $token, 2)[0];
    DB::table('personal_access_tokens')
        ->where('id', $tokenId)
        ->update(['created_at' => now()->subMinutes(1441)]);

    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/auth/me')
        ->assertStatus(401)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);
});
