<?php

use App\Actions\Campaigns\DispatchDailyPromotionalCampaignAction;
use App\Models\Book;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\Genre;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function seedBenchmarkPublishedBook(): Book
{
    $author = new User([
        'name' => 'Benchmark Author',
        'email' => 'bench-author-'.uniqid('', true).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $author->role = User::ROLE_AUTHOR;
    $author->save();

    $genre = Genre::firstOrCreate(
        ['slug' => 'benchmark-fiction'],
        ['name' => 'Benchmark Fiction', 'active' => true]
    );

    return Book::create([
        'user_id' => $author->id,
        'genre_id' => $genre->id,
        'title' => 'Benchmark Featured Book',
        'description' => 'A published book used to render static campaign templates for the 5,000-subscriber benchmark.',
        'price' => '9.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);
}

function createBenchmarkAdmin(): User
{
    $admin = new User([
        'name' => 'Benchmark Admin',
        'email' => 'bench-admin-'.uniqid('', true).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $admin->role = User::ROLE_ADMIN;
    $admin->save();

    return $admin;
}

test('5000-subscriber dispatch benchmark stays within O(1) memory, bounded SQL query budget, and idempotency invariants', function () {
    // Isolate subscriber pool cleanly inside the DatabaseTransactions wrapper.
    DailyCampaignDelivery::query()->delete();
    DailyCampaign::query()->delete();
    NewsletterSubscriber::query()->delete();

    seedBenchmarkPublishedBook();

    config()->set('bookboost.campaigns.chunk_size', 250);
    config()->set('bookboost.campaigns.rate_limit_throttle_enabled', false);
    config()->set('services.brevo.api_key', 'fake-brevo-benchmark-key');

    $now = now();
    $rows = [];
    $prefix = Str::lower(Str::random(6));

    for ($i = 1; $i <= 5000; $i++) {
        $rows[] = [
            'email' => "bench-sub-{$prefix}-{$i}@example.com",
            'status' => NewsletterSubscriber::STATUS_SUBSCRIBED,
            'unsubscribe_token' => Str::random(24),
            'subscribed_at' => $now,
            'unsubscribed_at' => null,
            'bounced_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    for ($i = 1; $i <= 100; $i++) {
        $rows[] = [
            'email' => "bench-unsub-{$prefix}-{$i}@example.com",
            'status' => NewsletterSubscriber::STATUS_UNSUBSCRIBED,
            'unsubscribe_token' => Str::random(24),
            'subscribed_at' => $now->copy()->subDays(5),
            'unsubscribed_at' => $now->copy()->subDay(),
            'bounced_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    for ($i = 1; $i <= 100; $i++) {
        $rows[] = [
            'email' => "bench-bounce-{$prefix}-{$i}@example.com",
            'status' => NewsletterSubscriber::STATUS_BOUNCED,
            'unsubscribe_token' => Str::random(24),
            'subscribed_at' => $now->copy()->subDays(5),
            'unsubscribed_at' => null,
            'bounced_at' => $now->copy()->subDay(),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('newsletter_subscribers')->insert($chunk);
    }

    unset($rows);

    $ineligibleIds = NewsletterSubscriber::query()
        ->whereIn('status', [
            NewsletterSubscriber::STATUS_UNSUBSCRIBED,
            NewsletterSubscriber::STATUS_BOUNCED,
        ])
        ->pluck('id')
        ->all();

    expect($ineligibleIds)->toHaveCount(200);

    Bus::fake();
    Http::fake([
        'https://api.brevo.com/*' => Http::response(['messageId' => '<bench@brevo.test>'], 201),
    ]);

    $campaignDate = '2026-12-20';
    $action = app(DispatchDailyPromotionalCampaignAction::class);

    $startMem = memory_get_usage(true);
    $peakBefore = memory_get_peak_usage(true);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = hrtime(true);

    $campaign = $action->execute($campaignDate);

    $elapsedMs = (hrtime(true) - $t0) / 1_000_000;
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    $peakDeltaMb = max(0.0, (memory_get_peak_usage(true) - $peakBefore) / 1024 / 1024);
    $currentDeltaMb = (memory_get_usage(true) - $startMem) / 1024 / 1024;

    fwrite(STDOUT, sprintf(
        "\n[BENCHMARK 5,000-Subscriber Dispatch] elapsed=%.2f ms | queries=%d | peak_delta=%.2f MB | current_delta=%.2f MB\n",
        $elapsedMs,
        $queryCount,
        $peakDeltaMb,
        $currentDeltaMb,
    ));

    expect($campaign->total_eligible)->toBe(5000)
        ->and($campaign->run_type)->toBe(DailyCampaign::RUN_TYPE_DAILY)
        ->and($campaign->unique_daily_key)->toBe("daily:{$campaignDate}")
        ->and(DailyCampaignDelivery::query()->where('campaign_id', $campaign->id)->count())->toBe(5000)
        ->and(DailyCampaignDelivery::query()->where('campaign_id', $campaign->id)->whereIn('subscriber_id', $ineligibleIds)->count())->toBe(0)
        ->and($queryCount)->toBeLessThanOrEqual(85)
        ->and($peakDeltaMb)->toBeLessThan(32.0)
        ->and($elapsedMs)->toBeLessThan(5000.0);

    Bus::assertBatched(function (PendingBatch $batch): bool {
        return $batch->queue() === 'campaigns'
            && $batch->connection() === 'redis'
            && $batch->jobs->count() === 5000;
    });

    // Repeat dispatch on the same calendar date -> 0 duplicate deliveries inserted.
    $secondCampaign = $action->execute($campaignDate);

    expect($secondCampaign->id)->toBe($campaign->id)
        ->and(DailyCampaign::query()->where('unique_daily_key', "daily:{$campaignDate}")->count())->toBe(1)
        ->and(DailyCampaignDelivery::query()->where('campaign_id', $campaign->id)->count())->toBe(5000);
});

test('analytics aggregation across 30 campaigns and 600+ delivery CSV streaming stay within query, latency, and memory budgets', function () {
    DailyCampaignDelivery::query()->delete();
    DailyCampaign::query()->delete();
    NewsletterSubscriber::query()->delete();

    $admin = createBenchmarkAdmin();
    $adminToken = $admin->createToken('benchmark')->plainTextToken;

    $now = now();
    $prefix = Str::lower(Str::random(6));

    // Bulk-insert 650 subscribers so we can seed 600 deliveries on one campaign + deliveries across 29 others.
    $subscriberRows = [];
    for ($i = 1; $i <= 650; $i++) {
        $subscriberRows[] = [
            'email' => "analytics-sub-{$prefix}-{$i}@example.com",
            'status' => $i <= 620 ? NewsletterSubscriber::STATUS_SUBSCRIBED : NewsletterSubscriber::STATUS_UNSUBSCRIBED,
            'unsubscribe_token' => Str::random(24),
            'subscribed_at' => $now->copy()->subDays(10),
            'unsubscribed_at' => $i <= 620 ? null : $now->copy()->subDays(2),
            'bounced_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($subscriberRows, 500) as $chunk) {
        DB::table('newsletter_subscribers')->insert($chunk);
    }

    $subscriberIds = NewsletterSubscriber::query()
        ->orderBy('id')
        ->limit(600)
        ->pluck('id', 'email');

    $subscriberIdList = $subscriberIds->values()->all();
    $subscriberEmailList = $subscriberIds->keys()->all();

    $expectedEligible = 0;
    $expectedSent = 0;
    $expectedFailed = 0;
    $expectedOpened = 0;
    $expectedClicked = 0;
    $expectedProceeded = 0;
    $expectedIgnored = 0;
    $expectedUnsubscribed = 0;
    $expectedBounced = 0;

    $largeCampaign = null;
    $deliveryBuffer = [];

    for ($dayIndex = 0; $dayIndex < 30; $dayIndex++) {
        $date = $now->copy()->subDays(29 - $dayIndex)->toDateString();
        $deliveryTargetCount = $dayIndex === 29 ? 600 : 12;

        $campaign = DailyCampaign::create([
            'campaign_date' => $date,
            'run_type' => $dayIndex % 5 === 0 ? DailyCampaign::RUN_TYPE_TEST : DailyCampaign::RUN_TYPE_DAILY,
            'unique_daily_key' => $dayIndex % 5 === 0 ? null : "daily:{$date}",
            'status' => DailyCampaign::STATUS_COMPLETED,
            'subject' => "Benchmark Campaign Day {$dayIndex}",
            'rendered_html' => '<p>Benchmark HTML</p>',
            'rendered_text' => 'Benchmark Text',
            'total_eligible' => $deliveryTargetCount,
            'started_at' => $now->copy()->subDays(29 - $dayIndex),
            'completed_at' => $now->copy()->subDays(29 - $dayIndex)->addMinutes(5),
        ]);

        if ($dayIndex === 29) {
            $largeCampaign = $campaign;
        }

        for ($j = 0; $j < $deliveryTargetCount; $j++) {
            $isFailed = $j % 10 === 9;
            $isSent = ! $isFailed;
            $isOpened = $isSent && $j % 2 === 0;
            $isClicked = $isOpened && $j % 4 === 0;
            $isProceeded = $isClicked && $j % 8 === 0;
            $isUnsubscribed = $isSent && $j % 20 === 11;
            $isBounced = $isFailed && $j % 20 === 19;

            $expectedEligible++;
            if ($isSent) {
                $expectedSent++;
            }
            if ($isFailed) {
                $expectedFailed++;
            }
            if ($isOpened) {
                $expectedOpened++;
            }
            if ($isClicked) {
                $expectedClicked++;
            }
            if ($isProceeded) {
                $expectedProceeded++;
            }
            if ($isSent && ! $isOpened && ! $isClicked && ! $isUnsubscribed) {
                $expectedIgnored++;
            }
            if ($isUnsubscribed) {
                $expectedUnsubscribed++;
            }
            if ($isBounced) {
                $expectedBounced++;
            }

            $deliveryBuffer[] = [
                'public_token' => Str::random(24),
                'campaign_id' => $campaign->id,
                'subscriber_id' => $subscriberIdList[$j],
                'recipient_email' => $subscriberEmailList[$j],
                'status' => $isSent ? DailyCampaignDelivery::STATUS_SENT : DailyCampaignDelivery::STATUS_FAILED,
                'brevo_message_id' => $isSent ? "<bench-{$dayIndex}-{$j}@brevo.test>" : null,
                'attempts' => 1,
                'sent_at' => $isSent ? $now : null,
                'failed_at' => $isFailed ? $now : null,
                'error_message' => $isFailed ? 'Benchmark simulated failure' : null,
                'opened_at' => $isOpened ? $now : null,
                'open_count' => $isOpened ? 1 : 0,
                'clicked_at' => $isClicked ? $now : null,
                'click_count' => $isClicked ? 1 : 0,
                'proceeded_at' => $isProceeded ? $now : null,
                'unsubscribed_at' => $isUnsubscribed ? $now : null,
                'bounced_at' => $isBounced ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($deliveryBuffer) >= 500) {
                DB::table('daily_campaign_deliveries')->insert($deliveryBuffer);
                $deliveryBuffer = [];
            }
        }
    }

    if ($deliveryBuffer !== []) {
        DB::table('daily_campaign_deliveries')->insert($deliveryBuffer);
    }

    // 1. Analytics aggregation benchmark across 30 seeded campaigns.
    DB::flushQueryLog();
    DB::enableQueryLog();
    $t0 = hrtime(true);

    $analyticsRes = $this->withToken($adminToken)->getJson('/api/admin/campaigns/analytics');

    $analyticsMs = (hrtime(true) - $t0) / 1_000_000;
    $analyticsQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    fwrite(STDOUT, sprintf(
        "[BENCHMARK 30-Campaign Analytics] elapsed=%.2f ms | queries=%d\n",
        $analyticsMs,
        $analyticsQueries,
    ));

    $analyticsRes->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.kpis.total_campaigns', 30)
        ->assertJsonPath('data.kpis.total_eligible', $expectedEligible)
        ->assertJsonPath('data.kpis.sent_count', $expectedSent)
        ->assertJsonPath('data.kpis.failed_count', $expectedFailed)
        ->assertJsonPath('data.kpis.opened_count', $expectedOpened)
        ->assertJsonPath('data.kpis.clicked_count', $expectedClicked)
        ->assertJsonPath('data.kpis.proceeded_count', $expectedProceeded)
        ->assertJsonPath('data.kpis.ignored_count', $expectedIgnored)
        ->assertJsonPath('data.kpis.unsubscribed_count', $expectedUnsubscribed)
        ->assertJsonPath('data.kpis.bounced_count', $expectedBounced)
        ->assertJsonPath('data.subscriber_health.subscribed', 620)
        ->assertJsonPath('data.subscriber_health.unsubscribed', 30)
        ->assertJsonPath('data.subscriber_health.total', 650);

    expect($analyticsQueries)->toBeLessThanOrEqual(12)
        ->and($analyticsMs)->toBeLessThan(300.0);

    // 2. Streaming CSV export benchmark over the 600-delivery campaign.
    expect($largeCampaign)->not->toBeNull();

    $exportPeakBefore = memory_get_peak_usage(true);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $exportT0 = hrtime(true);

    $exportRes = $this->withToken($adminToken)
        ->get("/api/admin/campaigns/{$largeCampaign->public_token}/export/deliveries");

    $csvContent = $exportRes->streamedContent();

    $exportMs = (hrtime(true) - $exportT0) / 1_000_000;
    $exportQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    $exportPeakDeltaMb = max(0.0, (memory_get_peak_usage(true) - $exportPeakBefore) / 1024 / 1024);

    fwrite(STDOUT, sprintf(
        "[BENCHMARK 600-Delivery CSV Export] elapsed=%.2f ms | queries=%d | peak_delta=%.2f MB\n",
        $exportMs,
        $exportQueries,
        $exportPeakDeltaMb,
    ));

    $exportRes->assertOk();
    expect((string) $exportRes->headers->get('Content-Type'))->toContain('text/csv');

    $lines = preg_split("/\r\n|\n|\r/", trim($csvContent));
    expect($lines)->toHaveCount(601)
        ->and($exportQueries)->toBeLessThanOrEqual(12)
        ->and($exportPeakDeltaMb)->toBeLessThan(16.0);
});
