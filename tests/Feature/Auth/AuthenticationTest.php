<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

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
