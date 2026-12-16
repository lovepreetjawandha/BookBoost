<?php

use App\Jobs\SendCampaignDeliveryJob;
use App\Models\AdminActionLog;
use App\Models\AdminNotification;
use App\Models\Book;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function createCampaignAdminUser(string $role = User::ROLE_ADMIN): User
{
    $user = new User([
        'name' => $role === User::ROLE_ADMIN ? 'Campaign Admin' : 'Campaign Author',
        'email' => $role.'-'.Str::random(8).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $user->role = $role;
    $user->save();

    return $user;
}

function seedCampaignWithDeliveries(array $campaignOverrides, array $deliverySpecs): DailyCampaign
{
    $campaign = DailyCampaign::create(array_merge([
        'campaign_date' => '2026-12-15',
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_COMPLETED,
        'subject' => 'Daily BookBoost Featured Picks',
        'rendered_html' => '<p>Featured</p>',
        'rendered_text' => 'Featured',
        'total_eligible' => count($deliverySpecs),
        'sent_count' => 0,
        'failed_count' => 0,
        'opened_count' => 0,
        'clicked_count' => 0,
        'proceeded_count' => 0,
        'unsubscribed_count' => 0,
        'bounced_count' => 0,
        'started_at' => now()->subHours(2),
        'completed_at' => now()->subHour(),
    ], $campaignOverrides));

    $counts = [
        'sent_count' => 0,
        'failed_count' => 0,
        'opened_count' => 0,
        'clicked_count' => 0,
        'proceeded_count' => 0,
        'unsubscribed_count' => 0,
        'bounced_count' => 0,
    ];

    foreach ($deliverySpecs as $index => $spec) {
        $subStatus = $spec['subscriber_status'] ?? NewsletterSubscriber::STATUS_SUBSCRIBED;
        $email = $spec['email'] ?? ('reader-'.$index.'-'.Str::random(6).'@example.com');

        $subscriber = new NewsletterSubscriber([
            'email' => $email,
            'subscribed_at' => now()->subDays(5),
        ]);
        $subscriber->status = $subStatus;
        $subscriber->unsubscribed_at = $subStatus === NewsletterSubscriber::STATUS_UNSUBSCRIBED ? now()->subDay() : null;
        $subscriber->bounced_at = $subStatus === NewsletterSubscriber::STATUS_BOUNCED ? now()->subDay() : null;
        $subscriber->save();

        $status = $spec['status'] ?? DailyCampaignDelivery::STATUS_SENT;
        $openedAt = $spec['opened_at'] ?? null;
        $clickedAt = $spec['clicked_at'] ?? null;
        $proceededAt = $spec['proceeded_at'] ?? null;
        $unsubscribedAt = $spec['unsubscribed_at'] ?? null;
        $bouncedAt = $spec['bounced_at'] ?? null;

        DailyCampaignDelivery::create([
            'campaign_id' => $campaign->id,
            'subscriber_id' => $subscriber->id,
            'recipient_email' => $email,
            'status' => $status,
            'brevo_message_id' => $status === DailyCampaignDelivery::STATUS_SENT ? '<msg-'.Str::random(8).'@mail>' : null,
            'attempts' => $status === DailyCampaignDelivery::STATUS_PENDING ? 0 : 1,
            'sent_at' => $status === DailyCampaignDelivery::STATUS_SENT ? now()->subMinutes(50) : null,
            'failed_at' => $status === DailyCampaignDelivery::STATUS_FAILED ? now()->subMinutes(50) : null,
            'error_message' => $spec['error_message'] ?? null,
            'opened_at' => $openedAt,
            'open_count' => $openedAt !== null ? 1 : 0,
            'clicked_at' => $clickedAt,
            'click_count' => $clickedAt !== null ? 1 : 0,
            'proceeded_at' => $proceededAt,
            'unsubscribed_at' => $unsubscribedAt,
            'bounced_at' => $bouncedAt,
        ]);

        if ($status === DailyCampaignDelivery::STATUS_SENT) {
            $counts['sent_count']++;
        } elseif ($status === DailyCampaignDelivery::STATUS_FAILED) {
            $counts['failed_count']++;
        }
        if ($openedAt !== null) {
            $counts['opened_count']++;
        }
        if ($clickedAt !== null) {
            $counts['clicked_count']++;
        }
        if ($proceededAt !== null) {
            $counts['proceeded_count']++;
        }
        if ($unsubscribedAt !== null) {
            $counts['unsubscribed_count']++;
        }
        if ($bouncedAt !== null) {
            $counts['bounced_count']++;
        }
    }

    $campaign->forceFill($counts)->save();

    return $campaign->fresh();
}

test('admin campaign endpoints require authentication and admin role', function () {
    $author = createCampaignAdminUser(User::ROLE_AUTHOR);
    $authorToken = $author->createToken('test')->plainTextToken;

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-16',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'status' => DailyCampaign::STATUS_COMPLETED,
        'subject' => 'Auth Check',
        'rendered_html' => '<p>Hi</p>',
        'rendered_text' => 'Hi',
    ]);

    $notification = AdminNotification::create([
        'type' => AdminNotification::TYPE_CAMPAIGN_COMPLETED,
        'title' => 'Completed',
        'message' => 'Done',
    ]);

    $this->getJson('/api/admin/campaigns/analytics')->assertStatus(401);
    $this->getJson('/api/admin/campaigns')->assertStatus(401);
    $this->postJson('/api/admin/campaigns/run', [])->assertStatus(401);
    $this->getJson('/api/admin/notifications')->assertStatus(401);

    $this->withToken($authorToken)->getJson('/api/admin/campaigns/analytics')->assertStatus(403);
    $this->withToken($authorToken)->getJson('/api/admin/campaigns')->assertStatus(403);
    $this->withToken($authorToken)->getJson("/api/admin/campaigns/{$campaign->public_token}/deliveries")->assertStatus(403);
    $this->withToken($authorToken)->postJson('/api/admin/campaigns/run', [])->assertStatus(403);
    $this->withToken($authorToken)->postJson("/api/admin/campaigns/{$campaign->public_token}/retry-failed")->assertStatus(403);
    $this->withToken($authorToken)->get('/api/admin/campaigns/export/summary')->assertStatus(403);
    $this->withToken($authorToken)->get("/api/admin/campaigns/{$campaign->public_token}/export/deliveries")->assertStatus(403);
    $this->withToken($authorToken)->getJson('/api/admin/notifications')->assertStatus(403);
    $this->withToken($authorToken)->postJson("/api/admin/notifications/{$notification->public_token}/read")->assertStatus(403);
});

test('analytics endpoint computes exact KPIs, ignored count, daily series, pipeline stages, subscriber health, and cross-filtering', function () {
    $admin = createCampaignAdminUser(User::ROLE_ADMIN);
    $adminToken = $admin->createToken('test')->plainTextToken;

    // Campaign 1 (daily, 2026-12-14): 6 deliveries
    // - 1 sent + opened + clicked + proceeded
    // - 1 sent + opened only
    // - 1 sent + unsubscribed (not opened/clicked -> NOT counted as ignored because unsubscribed_at IS NOT NULL)
    // - 1 sent + ignored (opened_at NULL, clicked_at NULL, unsubscribed_at NULL)
    // - 1 failed + bounced
    // - 1 pending
    $dailyOne = seedCampaignWithDeliveries([
        'campaign_date' => '2026-12-14',
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => 'daily:2026-12-14',
        'status' => DailyCampaign::STATUS_DISPATCHING,
    ], [
        [
            'status' => DailyCampaignDelivery::STATUS_SENT,
            'opened_at' => now()->subMinutes(40),
            'clicked_at' => now()->subMinutes(35),
            'proceeded_at' => now()->subMinutes(30),
        ],
        [
            'status' => DailyCampaignDelivery::STATUS_SENT,
            'opened_at' => now()->subMinutes(38),
        ],
        [
            'status' => DailyCampaignDelivery::STATUS_SENT,
            'unsubscribed_at' => now()->subMinutes(25),
            'subscriber_status' => NewsletterSubscriber::STATUS_UNSUBSCRIBED,
        ],
        [
            'status' => DailyCampaignDelivery::STATUS_SENT,
        ],
        [
            'status' => DailyCampaignDelivery::STATUS_FAILED,
            'bounced_at' => now()->subMinutes(45),
            'subscriber_status' => NewsletterSubscriber::STATUS_BOUNCED,
            'error_message' => 'Hard bounce',
        ],
        [
            'status' => DailyCampaignDelivery::STATUS_PENDING,
        ],
    ]);

    // Campaign 2 (test, 2026-12-16): 2 deliveries (1 sent+ignored, 1 sent+opened)
    $testRun = seedCampaignWithDeliveries([
        'campaign_date' => '2026-12-16',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_COMPLETED,
    ], [
        [
            'status' => DailyCampaignDelivery::STATUS_SENT,
        ],
        [
            'status' => DailyCampaignDelivery::STATUS_SENT,
            'opened_at' => now()->subMinutes(10),
        ],
    ]);

    $response = $this->withToken($adminToken)->getJson('/api/admin/campaigns/analytics?from=2026-12-14&to=2026-12-16&run_type=all');

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'error' => null,
        ])
        ->assertJsonStructure([
            'data' => [
                'kpis' => [
                    'total_campaigns', 'total_eligible', 'pending_count', 'sent_count', 'failed_count',
                    'opened_count', 'clicked_count', 'proceeded_count', 'ignored_count',
                    'unsubscribed_count', 'bounced_count',
                    'delivery_rate', 'open_rate', 'click_rate', 'proceed_rate',
                    'ignored_rate', 'unsubscribe_rate', 'bounce_rate',
                ],
                'daily_series',
                'pipeline' => [
                    'eligible', 'queued_pending', 'sent', 'opened', 'interested',
                    'proceeded', 'failed', 'ignored', 'unsubscribed', 'bounced',
                ],
                'subscriber_health' => ['subscribed', 'unsubscribed', 'bounced', 'total'],
            ],
        ]);

    $kpis = $response->json('data.kpis');
    expect($kpis['total_campaigns'])->toBe(2)
        ->and($kpis['total_eligible'])->toBe(8)
        ->and($kpis['pending_count'])->toBe(1)
        ->and($kpis['sent_count'])->toBe(6)
        ->and($kpis['failed_count'])->toBe(1)
        ->and($kpis['opened_count'])->toBe(3)
        ->and($kpis['clicked_count'])->toBe(1)
        ->and($kpis['proceeded_count'])->toBe(1)
        ->and($kpis['ignored_count'])->toBe(2)
        ->and($kpis['unsubscribed_count'])->toBe(1)
        ->and($kpis['bounced_count'])->toBe(1)
        ->and((float) $kpis['delivery_rate'])->toBe(75.0)
        ->and((float) $kpis['open_rate'])->toBe(50.0)
        ->and((float) $kpis['ignored_rate'])->toBe(round((2 / 6) * 100, 2));

    $series = $response->json('data.daily_series');
    expect($series)->toHaveCount(2)
        ->and($series[0]['date'])->toBe('2026-12-14')
        ->and($series[0]['campaign_token'])->toBe($dailyOne->public_token)
        ->and($series[0]['ignored'])->toBe(1)
        ->and($series[0]['pending'])->toBe(1)
        ->and($series[1]['date'])->toBe('2026-12-16')
        ->and($series[1]['campaign_token'])->toBe($testRun->public_token)
        ->and($series[1]['ignored'])->toBe(1);

    $pipeline = $response->json('data.pipeline');
    expect($pipeline['eligible'])->toBe(8)
        ->and($pipeline['queued_pending'])->toBe(1)
        ->and($pipeline['sent'])->toBe(6)
        ->and($pipeline['opened'])->toBe(3)
        ->and($pipeline['interested'])->toBe(1)
        ->and($pipeline['proceeded'])->toBe(1)
        ->and($pipeline['failed'])->toBe(1)
        ->and($pipeline['ignored'])->toBe(2)
        ->and($pipeline['unsubscribed'])->toBe(1)
        ->and($pipeline['bounced'])->toBe(1);

    // Filter by run_type=daily
    $dailyOnly = $this->withToken($adminToken)->getJson('/api/admin/campaigns/analytics?run_type=daily');
    $dailyOnly->assertOk();
    expect($dailyOnly->json('data.kpis.total_campaigns'))->toBe(1)
        ->and($dailyOnly->json('data.kpis.total_eligible'))->toBe(6);

    // Cross-filter by campaign_token
    $singleCampaign = $this->withToken($adminToken)->getJson("/api/admin/campaigns/analytics?campaign_token={$testRun->public_token}");
    $singleCampaign->assertOk();
    expect($singleCampaign->json('data.kpis.total_campaigns'))->toBe(1)
        ->and($singleCampaign->json('data.kpis.sent_count'))->toBe(2)
        ->and($singleCampaign->json('data.kpis.opened_count'))->toBe(1)
        ->and($singleCampaign->json('data.kpis.ignored_count'))->toBe(1);
});

test('campaigns index and deliveries drill-down support filtering, pagination, and numeric id rejection', function () {
    $admin = createCampaignAdminUser(User::ROLE_ADMIN);
    $adminToken = $admin->createToken('test')->plainTextToken;

    $daily = seedCampaignWithDeliveries([
        'campaign_date' => '2026-12-14',
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => 'daily:2026-12-14',
    ], [
        [
            'email' => 'alice.proceeded@example.com',
            'status' => DailyCampaignDelivery::STATUS_SENT,
            'opened_at' => now()->subMinutes(20),
            'clicked_at' => now()->subMinutes(15),
            'proceeded_at' => now()->subMinutes(10),
        ],
        [
            'email' => 'bob.ignored@example.com',
            'status' => DailyCampaignDelivery::STATUS_SENT,
        ],
        [
            'email' => 'carol.failed@example.com',
            'status' => DailyCampaignDelivery::STATUS_FAILED,
            'error_message' => 'Mailbox full',
        ],
    ]);

    seedCampaignWithDeliveries([
        'campaign_date' => '2026-12-16',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
    ], [
        ['email' => 'test@example.com', 'status' => DailyCampaignDelivery::STATUS_SENT],
    ]);

    $listResponse = $this->withToken($adminToken)->getJson('/api/admin/campaigns?run_type=test');
    $listResponse->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.run_type', DailyCampaign::RUN_TYPE_TEST);

    expect($listResponse->json('data.0'))->not->toHaveKey('id');

    // Numeric ID returns 404
    $this->withToken($adminToken)->getJson("/api/admin/campaigns/{$daily->id}/deliveries")->assertStatus(404);

    // Filter deliveries by engagement=ignored
    $ignored = $this->withToken($adminToken)->getJson("/api/admin/campaigns/{$daily->public_token}/deliveries?engagement=ignored");
    $ignored->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.recipient_email', 'bob.ignored@example.com')
        ->assertJsonPath('data.0.is_ignored', true);

    expect($ignored->json('data.0'))->not->toHaveKey('id');

    // Filter deliveries by status=failed & search
    $failedSearch = $this->withToken($adminToken)->getJson("/api/admin/campaigns/{$daily->public_token}/deliveries?status=failed&search=carol");
    $failedSearch->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.recipient_email', 'carol.failed@example.com');
});

test('admin can launch an isolated test batch without blocking midnight daily run and logs AdminActionLog', function () {
    Bus::fake();

    $admin = createCampaignAdminUser(User::ROLE_ADMIN);
    $author = createCampaignAdminUser(User::ROLE_AUTHOR);
    Book::create([
        'user_id' => $author->id,
        'title' => 'Featured Test Book',
        'description' => 'Book for test campaign dispatch.',
        'price' => '14.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $adminToken = $admin->createToken('test')->plainTextToken;

    // Attempting to send run_type=daily via admin endpoint is rejected
    $this->withToken($adminToken)->postJson('/api/admin/campaigns/run', [
        'run_type' => 'daily',
    ])->assertStatus(422);

    $response = $this->withToken($adminToken)->postJson('/api/admin/campaigns/run', [
        'date' => '2026-12-16',
        'limit' => 2,
        'test_emails' => ['qa-one@example.com', 'qa-two@example.com'],
    ]);

    $response->assertStatus(202)
        ->assertJson([
            'success' => true,
            'error' => null,
        ])
        ->assertJsonPath('data.run_type', DailyCampaign::RUN_TYPE_TEST)
        ->assertJsonPath('data.total_eligible', 2);

    $campaign = DailyCampaign::query()
        ->where('public_token', $response->json('data.public_token'))
        ->firstOrFail();

    expect($campaign->unique_daily_key)->toBeNull()
        ->and($campaign->run_type)->toBe(DailyCampaign::RUN_TYPE_TEST);

    Bus::assertBatched(function ($batch): bool {
        return $batch->queue() === config('bookboost.campaigns.queue', 'campaigns')
            && $batch->jobs->every(fn ($job): bool => $job instanceof SendCampaignDeliveryJob);
    });

    $log = AdminActionLog::query()
        ->where('admin_id', $admin->id)
        ->where('action', 'campaign.test_run')
        ->where('target_id', $campaign->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->metadata['campaign_token'])->toBe($campaign->public_token);
});

test('admin can retry failed deliveries for a campaign and logs AdminActionLog', function () {
    Bus::fake();

    $admin = createCampaignAdminUser(User::ROLE_ADMIN);
    $adminToken = $admin->createToken('test')->plainTextToken;

    $campaign = seedCampaignWithDeliveries([
        'campaign_date' => '2026-12-15',
        'status' => DailyCampaign::STATUS_COMPLETED_WITH_FAILURES,
    ], [
        ['status' => DailyCampaignDelivery::STATUS_SENT],
        ['status' => DailyCampaignDelivery::STATUS_FAILED, 'error_message' => 'Brevo 503'],
        ['status' => DailyCampaignDelivery::STATUS_FAILED, 'error_message' => 'Brevo 429'],
    ]);

    $response = $this->withToken($adminToken)->postJson("/api/admin/campaigns/{$campaign->public_token}/retry-failed");

    $response->assertOk()
        ->assertJsonPath('data.requeued_count', 2)
        ->assertJsonPath('data.campaign.status', DailyCampaign::STATUS_DISPATCHING)
        ->assertJsonPath('data.campaign.failed_count', 0);

    Bus::assertBatched(fn ($batch): bool => $batch->jobs->count() === 2);

    $log = AdminActionLog::query()
        ->where('admin_id', $admin->id)
        ->where('action', 'campaign.retry_failed')
        ->where('target_id', $campaign->id)
        ->first();

    expect($log)->not->toBeNull();
});

test('summary and deliveries CSV exports stream formula-safe CSV attachments', function () {
    $admin = createCampaignAdminUser(User::ROLE_ADMIN);
    $adminToken = $admin->createToken('test')->plainTextToken;

    $campaign = seedCampaignWithDeliveries([
        'campaign_date' => '2026-12-16',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'subject' => '=SUM(A1:A2) Promo',
    ], [
        [
            'email' => '+evil@example.com',
            'status' => DailyCampaignDelivery::STATUS_FAILED,
            'error_message' => '@cmd|"/C calc"!A0',
        ],
    ]);

    $summaryResponse = $this->withToken($adminToken)->get('/api/admin/campaigns/export/summary');
    $summaryResponse->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($summaryResponse->headers->get('Content-Type'))->toContain('text/csv')
        ->and($summaryResponse->headers->get('Content-Disposition'))->toContain('attachment;');

    $summaryCsv = $summaryResponse->streamedContent();
    expect($summaryCsv)->toContain("'=SUM(A1:A2) Promo");

    $deliveriesResponse = $this->withToken($adminToken)->get("/api/admin/campaigns/{$campaign->public_token}/export/deliveries");
    $deliveriesResponse->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($deliveriesResponse->headers->get('Content-Type'))->toContain('text/csv')
        ->and($deliveriesResponse->headers->get('Content-Disposition'))->toContain('attachment;');

    $deliveriesCsv = $deliveriesResponse->streamedContent();
    $lines = array_values(array_filter(explode("\n", trim($deliveriesCsv))));
    $row = str_getcsv($lines[1]);

    expect($row[1])->toBe("'+evil@example.com")
        ->and($row[8])->toBe("'@cmd|\"/C calc\"!A0");
});

test('admin notifications list includes unread_count in meta and marks read by public_token only', function () {
    $admin = createCampaignAdminUser(User::ROLE_ADMIN);
    $adminToken = $admin->createToken('test')->plainTextToken;

    $unreadOne = AdminNotification::create([
        'type' => AdminNotification::TYPE_CAMPAIGN_COMPLETED,
        'title' => 'Run 1 Complete',
        'message' => 'Delivered 100 emails.',
    ]);

    $unreadTwo = AdminNotification::create([
        'type' => AdminNotification::TYPE_CAMPAIGN_COMPLETED,
        'title' => 'Run 2 Complete',
        'message' => 'Delivered 200 emails.',
    ]);

    $alreadyRead = AdminNotification::create([
        'type' => AdminNotification::TYPE_CAMPAIGN_COMPLETED,
        'title' => 'Older Run',
        'message' => 'Delivered 50 emails.',
        'read_at' => now()->subDay(),
    ]);

    $list = $this->withToken($adminToken)->getJson('/api/admin/notifications');
    $list->assertOk()
        ->assertJsonPath('meta.unread_count', 2)
        ->assertJsonPath('meta.total', 3);

    expect($list->json('data.0'))->not->toHaveKey('id');

    // Numeric ID fails with 404
    $this->withToken($adminToken)->postJson("/api/admin/notifications/{$unreadOne->id}/read")->assertStatus(404);

    // Mark read by public_token
    $markRead = $this->withToken($adminToken)->postJson("/api/admin/notifications/{$unreadOne->public_token}/read");
    $markRead->assertOk()
        ->assertJsonPath('data.public_token', $unreadOne->public_token)
        ->assertJsonPath('meta.unread_count', 1);

    expect($markRead->json('data.read_at'))->not->toBeNull();
    expect($unreadTwo->fresh()->read_at)->toBeNull();
    expect($alreadyRead->fresh()->read_at)->not->toBeNull();
});
