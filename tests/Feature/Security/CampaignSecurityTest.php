<?php

use App\Models\AdminNotification;
use App\Models\Book;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\Genre;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\DailyPromotionTemplateRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function createCampaignSecurityUser(string $role = User::ROLE_AUTHOR, string $name = 'Security User'): User
{
    $user = new User([
        'name' => $name,
        'email' => $role.'-sec-'.uniqid('', true).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $user->role = $role;
    $user->save();

    return $user;
}

function createCampaignSecurityFixture(array $campaignOverrides = [], array $deliveryOverrides = [], array $subscriberOverrides = []): array
{
    $subscriber = new NewsletterSubscriber([
        'email' => $subscriberOverrides['email'] ?? ('sec-reader-'.Str::random(8).'@example.com'),
        'subscribed_at' => now()->subDays(3),
    ]);
    $subscriber->status = $subscriberOverrides['status'] ?? NewsletterSubscriber::STATUS_SUBSCRIBED;
    $subscriber->save();

    $campaign = DailyCampaign::create(array_merge([
        'campaign_date' => '2026-12-19',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_COMPLETED,
        'subject' => 'Security Verification Campaign',
        'rendered_html' => '<p>Security test body</p>',
        'rendered_text' => 'Security test body',
        'total_eligible' => 1,
        'sent_count' => 1,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(30),
    ], $campaignOverrides));

    $delivery = DailyCampaignDelivery::create(array_merge([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $subscriber->id,
        'recipient_email' => $deliveryOverrides['recipient_email'] ?? $subscriber->email,
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'brevo_message_id' => '<sec-msg-'.Str::random(10).'@brevo.test>',
        'attempts' => 1,
        'sent_at' => now()->subMinutes(40),
    ], $deliveryOverrides));

    return [$campaign->fresh(), $delivery->fresh(), $subscriber->fresh()];
}

function parseCsvStream(string $csvContent): array
{
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, $csvContent);
    rewind($stream);

    $rows = [];
    while (($row = fgetcsv($stream)) !== false) {
        $rows[] = $row;
    }

    fclose($stream);

    return $rows;
}

test('click tracking neutralizes open redirect payloads and enforces the strict internal BookBoost allowlist', function () {
    [$campaign, $delivery] = createCampaignSecurityFixture();

    $expectedAppHost = parse_url((string) config('app.url'), PHP_URL_HOST);

    $maliciousPayloads = [
        'https://evil.com/phish',
        'http://127.0.0.1:9999/steal',
        '//evil.com',
        '//evil.com/books',
        '/\\evil.com',
        '///evil.com',
        'javascript:alert(1)',
        'data:text/html,<script>alert(1)</script>',
        '%2f%2fevil.com',
        '/books/1',
        '/admin/campaigns',
        '/api/admin/authors',
    ];

    foreach ($maliciousPayloads as $payload) {
        $response = $this->get('/api/public/campaigns/track/click/'.$delivery->public_token.'?target='.urlencode($payload));

        $response->assertStatus(302);
        $location = (string) $response->headers->get('Location');
        $parsed = parse_url($location);

        expect($location)->not->toContain('evil.com')
            ->and($location)->not->toContain('127.0.0.1:9999')
            ->and($location)->not->toContain('javascript:')
            ->and($location)->not->toContain('data:')
            ->and($parsed['path'] ?? null)->toBe('/books')
            ->and($parsed['query'] ?? null)->toBe("bb_dt={$delivery->public_token}");

        if ($expectedAppHost !== null && $expectedAppHost !== '') {
            expect($parsed['host'] ?? null)->toBe($expectedAppHost);
        }

        $response->assertRedirect("/books?bb_dt={$delivery->public_token}");
    }

    // Unknown delivery token with an open-redirect payload also stays neutralized on /books without bb_dt.
    $unknownToken = Str::random(24);
    $unknownRes = $this->get("/api/public/campaigns/track/click/{$unknownToken}?target=".urlencode('https://evil.com/phish'));
    $unknownRes->assertRedirect('/books');
    expect((string) $unknownRes->headers->get('Location'))->not->toContain('evil.com')
        ->and((string) $unknownRes->headers->get('Location'))->not->toContain('bb_dt=');
});

test('CSV summary and deliveries exports neutralize formula injection payloads with leading single quotes', function () {
    $admin = createCampaignSecurityUser(User::ROLE_ADMIN, 'CSV Security Admin');
    $adminToken = $admin->createToken('csv-sec')->plainTextToken;

    $formulaPayloads = [
        "=CMD|'/C calc'!A0",
        '+SUM(1+1)',
        '-1+1',
        '@SUM(1+1)*cmd',
        "\t=1+1",
        ' =1+1',
    ];

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-21',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_COMPLETED_WITH_FAILURES,
        'subject' => "=CMD|'/C calc'!A0",
        'rendered_html' => '<p>CSV security test</p>',
        'rendered_text' => 'CSV security test',
        'total_eligible' => count($formulaPayloads),
        'failed_count' => count($formulaPayloads),
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(10),
    ]);

    foreach ($formulaPayloads as $index => $payload) {
        $subscriber = NewsletterSubscriber::create([
            'email' => "csv-sec-{$index}-".Str::random(6).'@example.com',
            'subscribed_at' => now()->subDays(2),
        ]);

        DailyCampaignDelivery::create([
            'campaign_id' => $campaign->id,
            'subscriber_id' => $subscriber->id,
            'recipient_email' => $payload,
            'status' => DailyCampaignDelivery::STATUS_FAILED,
            'attempts' => 1,
            'failed_at' => now()->subMinutes(20),
            'error_message' => $payload,
        ]);
    }

    // 1. Summary CSV export escapes formula-prefixed campaign subject.
    $summaryRes = $this->withToken($adminToken)
        ->get('/api/admin/campaigns/export/summary?campaign_token='.$campaign->public_token);

    $summaryRes->assertOk();
    $summaryRows = parseCsvStream($summaryRes->streamedContent());

    expect($summaryRows)->toHaveCount(2)
        ->and($summaryRows[1][1])->toBe($campaign->public_token)
        ->and($summaryRows[1][4])->toBe("'=CMD|'/C calc'!A0");

    // 2. Deliveries CSV export escapes every formula payload in recipient_email and error_message.
    $deliveriesRes = $this->withToken($adminToken)
        ->get("/api/admin/campaigns/{$campaign->public_token}/export/deliveries");

    $deliveriesRes->assertOk();
    $deliveryRows = parseCsvStream($deliveriesRes->streamedContent());
    $dataRows = array_slice($deliveryRows, 1);

    expect($dataRows)->toHaveCount(count($formulaPayloads));

    $exportedEmails = array_column($dataRows, 1);
    $exportedErrors = array_column($dataRows, 8);

    foreach ($formulaPayloads as $payload) {
        $expectedSanitized = "'".$payload;
        expect($exportedEmails)->toContain($expectedSanitized)
            ->and($exportedErrors)->toContain($expectedSanitized);
    }
});

test('Brevo webhook rejects forged, missing, or misconfigured secrets and handles replays idempotently', function () {
    config()->set('services.brevo.webhook_secret', 'strong_brevo_webhook_secret_12345');

    [$campaign, $delivery, $subscriber] = createCampaignSecurityFixture([], [
        'status' => DailyCampaignDelivery::STATUS_PENDING,
        'sent_at' => null,
        'brevo_message_id' => '<brevo-sec-123@smtp-relay.mailin.fr>',
    ]);

    $campaign->forceFill([
        'sent_count' => 0,
        'opened_count' => 0,
        'bounced_count' => 0,
        'unsubscribed_count' => 0,
    ])->save();

    $eventPayload = [
        'event' => 'hard_bounce',
        'message-id' => $delivery->brevo_message_id,
        'reason' => 'Mailbox does not exist',
    ];

    // Missing auth
    $this->postJson('/api/webhooks/brevo', $eventPayload)->assertStatus(401);

    // Wrong custom header
    $this->withHeaders(['X-BookBoost-Brevo-Token' => 'wrong_secret'])
        ->postJson('/api/webhooks/brevo', $eventPayload)
        ->assertStatus(401);

    // Prefix / near-miss timing attack token
    $this->withHeaders(['X-BookBoost-Brevo-Token' => 'strong_brevo_webhook_secret_1234X'])
        ->postJson('/api/webhooks/brevo', $eventPayload)
        ->assertStatus(401);

    // Empty and wrong Bearer tokens
    $this->withHeaders(['Authorization' => 'Bearer '])
        ->postJson('/api/webhooks/brevo', $eventPayload)
        ->assertStatus(401);

    $this->withHeaders(['Authorization' => 'Bearer wrong_bearer_token'])
        ->postJson('/api/webhooks/brevo', $eventPayload)
        ->assertStatus(401);

    // Wrong query token
    $this->postJson('/api/webhooks/brevo?token=wrong', $eventPayload)->assertStatus(401);

    // Malformed JSON even with valid secret -> 400
    $this->call('POST', '/api/webhooks/brevo', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_BOOKBOOST_BREVO_TOKEN' => 'strong_brevo_webhook_secret_12345',
    ], '{malformed-json')->assertStatus(400);

    // Fail-closed when webhook_secret is null or empty
    foreach ([null, ''] as $emptySecret) {
        config()->set('services.brevo.webhook_secret', $emptySecret);
        $this->withHeaders(['X-BookBoost-Brevo-Token' => 'strong_brevo_webhook_secret_12345'])
            ->postJson('/api/webhooks/brevo', $eventPayload)
            ->assertStatus(401);
        $this->postJson('/api/webhooks/brevo', $eventPayload)->assertStatus(401);
    }

    // Zero DB mutation after all invalid/forged attempts
    $delivery->refresh();
    $campaign->refresh();
    $subscriber->refresh();

    expect($delivery->status)->toBe(DailyCampaignDelivery::STATUS_PENDING)
        ->and($delivery->bounced_at)->toBeNull()
        ->and($subscriber->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED)
        ->and($campaign->bounced_count)->toBe(0);

    // Replay protection: valid signed event replayed 3 times increments counters only once.
    config()->set('services.brevo.webhook_secret', 'strong_brevo_webhook_secret_12345');

    for ($i = 0; $i < 3; $i++) {
        $this->withHeaders(['X-BookBoost-Brevo-Token' => 'strong_brevo_webhook_secret_12345'])
            ->postJson('/api/webhooks/brevo', $eventPayload)
            ->assertOk()
            ->assertJsonPath('data.processed', 1);
    }

    $delivery->refresh();
    $campaign->refresh();
    $subscriber->refresh();

    expect($delivery->status)->toBe(DailyCampaignDelivery::STATUS_FAILED)
        ->and($delivery->bounced_at)->not->toBeNull()
        ->and($subscriber->status)->toBe(NewsletterSubscriber::STATUS_BOUNCED)
        ->and($campaign->failed_count)->toBe(1)
        ->and($campaign->bounced_count)->toBe(1);
});

test('strict RBAC, numeric ID enumeration protection, and token validation guard all campaign and notification routes', function () {
    $author = createCampaignSecurityUser(User::ROLE_AUTHOR, 'RBAC Author');
    $authorToken = $author->createToken('rbac-author')->plainTextToken;

    [$campaign, $delivery, $subscriber] = createCampaignSecurityFixture();

    $notification = AdminNotification::create([
        'type' => AdminNotification::TYPE_CAMPAIGN_COMPLETED,
        'title' => 'RBAC Notification',
        'message' => 'Admin only notification.',
    ]);

    $admin = createCampaignSecurityUser(User::ROLE_ADMIN, 'RBAC Admin');
    $adminToken = $admin->createToken('rbac-admin')->plainTextToken;

    // 1. Unauthenticated guest -> 401 across ALL 9 admin campaign/notification endpoints.
    $this->getJson('/api/admin/campaigns/analytics')->assertStatus(401);
    $this->getJson('/api/admin/campaigns')->assertStatus(401);
    $this->getJson("/api/admin/campaigns/{$campaign->public_token}/deliveries")->assertStatus(401);
    $this->postJson('/api/admin/campaigns/run', [])->assertStatus(401);
    $this->postJson("/api/admin/campaigns/{$campaign->public_token}/retry-failed")->assertStatus(401);
    $this->get('/api/admin/campaigns/export/summary', ['Accept' => 'application/json'])->assertStatus(401);
    $this->get("/api/admin/campaigns/{$campaign->public_token}/export/deliveries", ['Accept' => 'application/json'])->assertStatus(401);
    $this->getJson('/api/admin/notifications')->assertStatus(401);
    $this->postJson("/api/admin/notifications/{$notification->public_token}/read")->assertStatus(401);

    // 2. Authenticated author -> 403 across ALL 9 admin campaign/notification endpoints.
    $this->withToken($authorToken)->getJson('/api/admin/campaigns/analytics')->assertStatus(403);
    $this->withToken($authorToken)->getJson('/api/admin/campaigns')->assertStatus(403);
    $this->withToken($authorToken)->getJson("/api/admin/campaigns/{$campaign->public_token}/deliveries")->assertStatus(403);
    $this->withToken($authorToken)->postJson('/api/admin/campaigns/run', [])->assertStatus(403);
    $this->withToken($authorToken)->postJson("/api/admin/campaigns/{$campaign->public_token}/retry-failed")->assertStatus(403);
    $this->withToken($authorToken)->get('/api/admin/campaigns/export/summary', ['Accept' => 'application/json'])->assertStatus(403);
    $this->withToken($authorToken)->get("/api/admin/campaigns/{$campaign->public_token}/export/deliveries", ['Accept' => 'application/json'])->assertStatus(403);
    $this->withToken($authorToken)->getJson('/api/admin/notifications')->assertStatus(403);
    $this->withToken($authorToken)->postJson("/api/admin/notifications/{$notification->public_token}/read")->assertStatus(403);

    // 3. Numeric ID probing -> ALL return 404 (even for authenticated admin).
    $this->app['auth']->forgetGuards();
    foreach (['1', (string) $campaign->id] as $numericCampaignKey) {
        $this->withToken($adminToken)->getJson("/api/admin/campaigns/{$numericCampaignKey}/deliveries")->assertStatus(404);
        $this->withToken($adminToken)->postJson("/api/admin/campaigns/{$numericCampaignKey}/retry-failed")->assertStatus(404);
        $this->withToken($adminToken)->get("/api/admin/campaigns/{$numericCampaignKey}/export/deliveries", ['Accept' => 'application/json'])->assertStatus(404);
    }

    foreach (['1', (string) $notification->id] as $numericNotifKey) {
        $this->withToken($adminToken)->postJson("/api/admin/notifications/{$numericNotifKey}/read")->assertStatus(404);
    }

    foreach (['1', (string) $subscriber->id] as $numericSubKey) {
        $this->getJson("/api/public/newsletter/unsubscribe/{$numericSubKey}")->assertStatus(404);
        $this->postJson("/api/public/newsletter/unsubscribe/{$numericSubKey}")->assertStatus(404);
    }

    expect($notification->fresh()->read_at)->toBeNull()
        ->and($subscriber->fresh()->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED);

    // 4. Forged 24-char token on proceed -> 404; malformed <24 char token -> 422.
    $this->postJson('/api/public/campaigns/track/proceed', [
        'delivery_token' => Str::random(24),
    ])->assertStatus(404);

    $this->postJson('/api/public/campaigns/track/proceed', [
        'delivery_token' => 'short-token',
    ])->assertStatus(422);

    $this->postJson('/api/public/campaigns/track/proceed', [
        'delivery_token' => str_repeat('a', 25),
    ])->assertStatus(422);
});

test('campaign Blade template escapes XSS script tags and attribute breakouts in book title, synopsis, and author name', function () {
    // Isolate books table inside the test transaction so the seeded XSS book is rendered in the fallback/featured slot.
    DB::table('books')->delete();

    $xssTitle = "<script>alert('xss')</script>\" onmouseover=\"alert(1)";
    $xssAuthorName = "<script>alert('xss')</script>\" onmouseover=\"alert(1) Author";
    $xssSynopsis = "<script>alert('xss')</script>\" onmouseover=\"alert(1) Synopsis text exceeding minimum length.";

    $author = createCampaignSecurityUser(User::ROLE_AUTHOR, $xssAuthorName);
    $genre = Genre::firstOrCreate(
        ['slug' => 'xss-security-genre'],
        ['name' => "<script>alert('xss')</script>Genre", 'active' => true]
    );

    Book::create([
        'user_id' => $author->id,
        'genre_id' => $genre->id,
        'title' => $xssTitle,
        'description' => $xssSynopsis,
        'price' => '12.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    [$campaign, $delivery, $subscriber] = createCampaignSecurityFixture();

    $renderer = app(DailyPromotionTemplateRenderer::class);
    $rendered = $renderer->renderStaticTemplates('2026-12-22');

    $campaign->forceFill([
        'subject' => $rendered['subject'],
        'rendered_html' => $rendered['html'],
        'rendered_text' => $rendered['text'],
    ])->save();

    $personalized = $renderer->personalizeForDelivery($campaign, $delivery, $subscriber);

    foreach ([$rendered['html'], $personalized['html']] as $html) {
        expect($html)->not->toContain("<script>alert('xss')</script>")
            ->and($html)->not->toContain('" onmouseover="alert(1)')
            ->and($html)->toContain('&lt;script&gt;alert(&#039;xss&#039;)&lt;/script&gt;')
            ->and($html)->toContain('&quot; onmouseover=&quot;alert(1)');
    }
});
