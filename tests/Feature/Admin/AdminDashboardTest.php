<?php

use App\Models\AdminActionLog;
use App\Models\Book;
use App\Models\ContactInquiry;
use App\Models\NewsletterSubscriber;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

function createAdminTestUser(string $role = User::ROLE_AUTHOR, string $name = 'Test User', string $prefix = 'admin-test'): User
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

function createAdminTestInquiry(array $overrides = []): ContactInquiry
{
    $inquiry = new ContactInquiry([
        'name' => $overrides['name'] ?? 'Reader Jane',
        'email' => $overrides['email'] ?? 'reader-'.uniqid('', true).'@bookboost.test',
        'message' => $overrides['message'] ?? 'Hello, I have a question about promoting my upcoming release.',
    ]);
    $inquiry->status = $overrides['status'] ?? ContactInquiry::STATUS_PENDING;
    $inquiry->reply_message = $overrides['reply_message'] ?? null;
    $inquiry->replied_at = $overrides['replied_at'] ?? null;
    $inquiry->replied_by = $overrides['replied_by'] ?? null;
    $inquiry->save();

    return $inquiry;
}

test('non_admin_users_receive_403_across_all_admin_endpoints', function () {
    $author = createAdminTestUser(User::ROLE_AUTHOR, 'Author Blocked', 'author-blocked');
    $inquiry = createAdminTestInquiry();

    // Unauthenticated requests receive 401
    $this->getJson('/api/admin/authors')->assertStatus(401);
    $this->getJson('/api/admin/orders')->assertStatus(401);
    $this->getJson('/api/admin/inquiries')->assertStatus(401);
    $this->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => 'Thank you for contacting us.',
    ])->assertStatus(401);
    $this->getJson('/api/admin/subscribers')->assertStatus(401);

    // Authenticated author receives 403 across all admin endpoints
    $authorToken = $author->createToken('test')->plainTextToken;

    $this->withToken($authorToken)->getJson('/api/admin/authors')
        ->assertStatus(403)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    $this->withToken($authorToken)->getJson('/api/admin/orders')
        ->assertStatus(403);

    $this->withToken($authorToken)->getJson('/api/admin/inquiries')
        ->assertStatus(403);

    $this->withToken($authorToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => 'Thank you for contacting us.',
    ])->assertStatus(403);

    $this->withToken($authorToken)->getJson('/api/admin/subscribers')
        ->assertStatus(403);
});

test('admin_authors_returns_book_counts_accurately', function () {
    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Platform Admin', 'admin');
    $authorWithTwoBooks = createAdminTestUser(User::ROLE_AUTHOR, 'Clara TwoBooks', 'clara');
    $authorWithZeroBooks = createAdminTestUser(User::ROLE_AUTHOR, 'Marcus ZeroBooks', 'marcus');

    Book::create([
        'user_id' => $authorWithTwoBooks->id,
        'title' => 'First Book',
        'description' => 'First book description for admin test.',
        'price' => '12.50',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    Book::create([
        'user_id' => $authorWithTwoBooks->id,
        'title' => 'Second Draft Book',
        'description' => 'Second book description for admin test.',
        'price' => '18.00',
        'status' => Book::STATUS_DRAFT,
    ]);

    $adminToken = $admin->createToken('test')->plainTextToken;

    $response = $this->withToken($adminToken)->getJson('/api/admin/authors?per_page=50');

    $response->assertOk()
        ->assertJsonStructure([
            'success',
            'data' => [
                '*' => ['id', 'name', 'email', 'role', 'books_count', 'created_at'],
            ],
            'error',
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        ])
        ->assertJson([
            'success' => true,
            'error' => null,
        ]);

    $items = collect($response->json('data'));

    expect($items->firstWhere('id', $admin->id))->toBeNull();

    $clara = $items->firstWhere('id', $authorWithTwoBooks->id);
    $marcus = $items->firstWhere('id', $authorWithZeroBooks->id);

    expect($clara)->not->toBeNull()
        ->and($clara['books_count'])->toBe(2)
        ->and($clara['role'])->toBe(User::ROLE_AUTHOR)
        ->and($marcus)->not->toBeNull()
        ->and($marcus['books_count'])->toBe(0);
});

test('admin_reply_sends_brevo_email_marks_replied_and_writes_admin_action_log', function () {
    config()->set('services.brevo.api_key', 'fake-brevo-api-key-123');
    config()->set('mail.from.address', 'lovepreetjawandha1234@gmail.com');
    config()->set('mail.from.name', 'Lovepreet');

    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response([
            'messageId' => '<brevo-msg-001@smtp-relay.brevo.com>',
        ], 201),
    ]);

    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Admin Replier', 'replier');
    $inquiry = createAdminTestInquiry([
        'name' => 'Elena <Reader>',
        'email' => 'elena.reader@bookboost.test',
        'message' => 'Can I schedule a 7-day promotion next Friday?',
    ]);

    $adminToken = $admin->createToken('test')->plainTextToken;
    $replyBody = 'Yes, Elena! Choose the Newsletter Takeover plan from your Author Dashboard & select next Friday.';

    $response = $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => $replyBody,
    ]);

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
            'data' => [
                'id' => $inquiry->id,
                'public_token' => $inquiry->public_token,
                'status' => ContactInquiry::STATUS_REPLIED,
                'reply_message' => $replyBody,
                'replied_by' => $admin->id,
                'replied_by_admin' => [
                    'id' => $admin->id,
                    'name' => $admin->name,
                    'email' => $admin->email,
                ],
            ],
        ]);

    expect($response->json('data.replied_at'))->not->toBeNull();

    Http::assertSent(function (HttpClientRequest $request) use ($inquiry, $replyBody): bool {
        $data = $request->data();

        return $request->url() === 'https://api.brevo.com/v3/smtp/email'
            && $request->method() === 'POST'
            && $request->hasHeader('api-key', 'fake-brevo-api-key-123')
            && $request->hasHeader('Accept', 'application/json')
            && ($data['sender']['name'] ?? null) === 'Lovepreet'
            && ($data['sender']['email'] ?? null) === 'lovepreetjawandha1234@gmail.com'
            && ($data['to'][0]['email'] ?? null) === $inquiry->email
            && ($data['to'][0]['name'] ?? null) === $inquiry->name
            && ! empty($data['subject'])
            && str_contains((string) ($data['textContent'] ?? ''), $replyBody)
            && str_contains((string) ($data['htmlContent'] ?? ''), e($replyBody))
            && str_contains((string) ($data['htmlContent'] ?? ''), e($inquiry->name))
            && ! str_contains((string) ($data['htmlContent'] ?? ''), '<Reader>');
    });

    $inquiry->refresh();
    expect($inquiry->status)->toBe(ContactInquiry::STATUS_REPLIED)
        ->and($inquiry->reply_message)->toBe($replyBody)
        ->and($inquiry->replied_at)->not->toBeNull()
        ->and($inquiry->replied_by)->toBe($admin->id);

    $log = AdminActionLog::query()
        ->where('admin_id', $admin->id)
        ->where('action', 'inquiry.replied')
        ->where('target_type', ContactInquiry::class)
        ->where('target_id', $inquiry->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->ip_address)->not->toBeNull()
        ->and($log->metadata)->toBeArray()
        ->and($log->metadata['recipient_email'] ?? null)->toBe($inquiry->email);
});

test('brevo_api_failure_returns_502_and_leaves_inquiry_pending', function () {
    config()->set('services.brevo.api_key', 'fake-brevo-api-key-123');
    config()->set('mail.from.address', 'lovepreetjawandha1234@gmail.com');
    config()->set('mail.from.name', 'Lovepreet');

    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response([
            'code' => 'unauthorized',
            'message' => 'Key not found',
        ], 401),
    ]);

    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Admin Failure', 'fail-admin');
    $inquiry = createAdminTestInquiry();
    $adminToken = $admin->createToken('test')->plainTextToken;

    $response = $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => 'We received your message and are looking into it.',
    ]);

    $response->assertStatus(502)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    expect($response->json('error'))->toBeString()->not->toBeEmpty();

    $inquiry->refresh();
    expect($inquiry->status)->toBe(ContactInquiry::STATUS_PENDING)
        ->and($inquiry->reply_message)->toBeNull()
        ->and($inquiry->replied_at)->toBeNull()
        ->and($inquiry->replied_by)->toBeNull();

    expect(
        AdminActionLog::query()
            ->where('target_type', ContactInquiry::class)
            ->where('target_id', $inquiry->id)
            ->exists()
    )->toBeFalse();
});

test('missing_brevo_api_key_returns_502_without_calling_brevo_or_updating_inquiry', function () {
    config()->set('services.brevo.api_key', '');
    config()->set('mail.from.address', 'lovepreetjawandha1234@gmail.com');
    config()->set('mail.from.name', 'Lovepreet');

    Http::fake();

    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Admin NoKey', 'nokey-admin');
    $inquiry = createAdminTestInquiry();
    $adminToken = $admin->createToken('test')->plainTextToken;

    $response = $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => 'Trying to reply without API key configured.',
    ]);

    $response->assertStatus(502)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    Http::assertNothingSent();

    $inquiry->refresh();
    expect($inquiry->status)->toBe(ContactInquiry::STATUS_PENDING);
});

test('brevo_connection_exception_returns_502_and_leaves_inquiry_pending', function () {
    config()->set('services.brevo.api_key', 'fake-brevo-api-key-123');
    config()->set('mail.from.address', 'lovepreetjawandha1234@gmail.com');
    config()->set('mail.from.name', 'Lovepreet');

    Http::fake(function () {
        throw new ConnectionException('Connection timed out');
    });

    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Admin Timeout', 'timeout-admin');
    $inquiry = createAdminTestInquiry();
    $adminToken = $admin->createToken('test')->plainTextToken;

    $response = $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => 'Checking connection error handling cleanly.',
    ]);

    $response->assertStatus(502)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    $inquiry->refresh();
    expect($inquiry->status)->toBe(ContactInquiry::STATUS_PENDING);
});

test('replying_to_already_replied_inquiry_returns_409', function () {
    config()->set('services.brevo.api_key', 'fake-brevo-api-key-123');
    Http::fake();

    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Admin Conflict', 'conflict-admin');
    $inquiry = createAdminTestInquiry([
        'status' => ContactInquiry::STATUS_REPLIED,
        'reply_message' => 'Initial reply already sent.',
        'replied_at' => now()->subHour(),
        'replied_by' => $admin->id,
    ]);

    $adminToken = $admin->createToken('test')->plainTextToken;

    $response = $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => 'Attempting a duplicate reply.',
    ]);

    $response->assertStatus(409)
        ->assertJson([
            'success' => false,
            'data' => null,
            'meta' => null,
        ]);

    Http::assertNothingSent();

    expect(
        AdminActionLog::query()
            ->where('target_type', ContactInquiry::class)
            ->where('target_id', $inquiry->id)
            ->exists()
    )->toBeFalse();
});

test('admin_orders_returns_paginated_orders_with_user_book_and_plan_relations', function () {
    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Admin Orders', 'orders-admin');
    $author = createAdminTestUser(User::ROLE_AUTHOR, 'Order Author', 'orders-author');
    $book = Book::create([
        'user_id' => $author->id,
        'title' => 'Promoted Novel',
        'description' => 'Book for admin orders endpoint test.',
        'cover_image' => 'covers/admin-order-cover.png',
        'price' => '15.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);
    $plan = PromotionPlan::create([
        'name' => 'Admin Test Plan',
        'slug' => 'admin-test-plan-'.uniqid('', true),
        'price' => '49.00',
        'description' => 'Plan description.',
        'duration_days' => 3,
        'active' => true,
    ]);
    $today = CarbonImmutable::today();
    $order = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $today->toDateString(),
        'promotion_ends_at' => $today->addDays(3)->toDateString(),
        'amount' => '49.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_admin_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $adminToken = $admin->createToken('test')->plainTextToken;

    $response = $this->withToken($adminToken)->getJson('/api/admin/orders?per_page=50');

    $response->assertOk()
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

    $found = collect($response->json('data'))->firstWhere('id', $order->id);

    expect($found)->not->toBeNull()
        ->and($found['public_token'])->toBe($order->public_token)
        ->and($found['amount'])->toBe('49.00')
        ->and($found['status'])->toBe(PromotionOrder::STATUS_PAID)
        ->and($found['user']['id'])->toBe($author->id)
        ->and($found['user']['email'])->toBe($author->email)
        ->and($found['book']['id'])->toBe($book->id)
        ->and($found['book']['public_token'])->toBe($book->public_token)
        ->and($found['book']['title'])->toBe('Promoted Novel')
        ->and($found['book']['cover_url'])->toBe("/api/public/covers/{$book->public_token}")
        ->and($found['plan']['id'])->toBe($plan->id)
        ->and($found['plan']['duration_days'])->toBe(3);
});

test('admin_inquiries_supports_optional_status_filtering_and_replied_by_relation', function () {
    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Admin Inquiries', 'inq-admin');
    $pendingInquiry = createAdminTestInquiry(['name' => 'Pending Person']);
    $repliedInquiry = createAdminTestInquiry([
        'name' => 'Replied Person',
        'status' => ContactInquiry::STATUS_REPLIED,
        'reply_message' => 'Already handled.',
        'replied_at' => now(),
        'replied_by' => $admin->id,
    ]);

    $adminToken = $admin->createToken('test')->plainTextToken;

    $pendingResponse = $this->withToken($adminToken)->getJson('/api/admin/inquiries?status=pending&per_page=50');
    $pendingResponse->assertOk();
    $pendingItems = collect($pendingResponse->json('data'));

    expect($pendingItems->firstWhere('id', $pendingInquiry->id))->not->toBeNull()
        ->and($pendingItems->firstWhere('id', $repliedInquiry->id))->toBeNull();

    $repliedResponse = $this->withToken($adminToken)->getJson('/api/admin/inquiries?status=replied&per_page=50');
    $repliedResponse->assertOk();
    $repliedItems = collect($repliedResponse->json('data'));
    $foundReplied = $repliedItems->firstWhere('id', $repliedInquiry->id);

    expect($foundReplied)->not->toBeNull()
        ->and($foundReplied['public_token'])->toBe($repliedInquiry->public_token)
        ->and($repliedItems->firstWhere('id', $pendingInquiry->id))->toBeNull()
        ->and($foundReplied['replied_by_admin']['id'])->toBe($admin->id)
        ->and($foundReplied['replied_by_admin']['name'])->toBe($admin->name);
});

test('admin_subscribers_returns_subscribers_ordered_by_subscribed_at_desc', function () {
    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Admin Subscribers', 'sub-admin');

    $older = NewsletterSubscriber::create([
        'email' => 'older-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now()->subDays(2),
    ]);
    $newer = NewsletterSubscriber::create([
        'email' => 'newer-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now()->addMinutes(5),
    ]);

    $adminToken = $admin->createToken('test')->plainTextToken;

    $response = $this->withToken($adminToken)->getJson('/api/admin/subscribers?per_page=50');

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
        ])
        ->assertJsonStructure([
            'success',
            'data' => [
                '*' => ['id', 'email', 'subscribed_at', 'created_at'],
            ],
            'error',
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        ]);

    $ids = collect($response->json('data'))->pluck('id')->all();
    $newerIndex = array_search($newer->id, $ids, true);
    $olderIndex = array_search($older->id, $ids, true);

    expect($newerIndex)->not->toBeFalse()
        ->and($olderIndex)->not->toBeFalse()
        ->and($newerIndex)->toBeLessThan($olderIndex);
});

test('admin_reply_validates_and_sanitizes_reply_message', function () {
    config()->set('services.brevo.api_key', 'fake-brevo-api-key-123');
    config()->set('mail.from.address', 'lovepreetjawandha1234@gmail.com');
    config()->set('mail.from.name', 'Lovepreet');
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<ok@brevo>'], 201),
    ]);

    $admin = createAdminTestUser(User::ROLE_ADMIN, 'Admin Validation', 'val-admin');
    $inquiry = createAdminTestInquiry();
    $adminToken = $admin->createToken('test')->plainTextToken;

    $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => '<b>   </b>   ',
    ])->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['reply_message']]);

    $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => '<b>Hi</b>',
    ])->assertStatus(422)
        ->assertJsonStructure(['success', 'data', 'error', 'meta', 'errors' => ['reply_message']]);

    Http::assertNothingSent();

    $this->withToken($adminToken)->postJson("/api/admin/inquiries/{$inquiry->public_token}/reply", [
        'reply_message' => '<p>Hello reader, thanks for reaching out.</p>',
    ])->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'reply_message' => 'Hello reader, thanks for reaching out.',
                'status' => ContactInquiry::STATUS_REPLIED,
            ],
        ]);
});
