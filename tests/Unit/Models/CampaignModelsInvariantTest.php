<?php

use App\Http\Resources\SubscriberResource;
use App\Models\AdminNotification;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\NewsletterSubscriber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;

test('newsletter subscriber auto-generates 24-char unsubscribe_token, defaults status to subscribed, and guards protected attributes', function () {
    $spoofed = new NewsletterSubscriber([
        'email' => 'guard-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now(),
        'status' => 'bounced',
        'unsubscribe_token' => 'spoofed-token-value',
        'unsubscribed_at' => now(),
        'bounced_at' => now(),
    ]);

    expect($spoofed->status)->toBeNull()
        ->and($spoofed->unsubscribe_token)->toBeNull()
        ->and($spoofed->unsubscribed_at)->toBeNull()
        ->and($spoofed->bounced_at)->toBeNull();

    $spoofed->save();
    $fresh = $spoofed->fresh();

    expect($fresh->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED)
        ->and($fresh->unsubscribe_token)->toMatch('/^[A-Za-z0-9]{24}$/')
        ->and($fresh->unsubscribe_token)->not->toBe('spoofed-token-value')
        ->and($fresh->unsubscribed_at)->toBeNull()
        ->and($fresh->bounced_at)->toBeNull();

    $second = NewsletterSubscriber::create([
        'email' => 'second-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now(),
    ]);

    expect($second->fresh()->unsubscribe_token)
        ->toMatch('/^[A-Za-z0-9]{24}$/')
        ->not->toBe($fresh->unsubscribe_token);
});

test('newsletter subscriber subscribed scope returns only subscribed rows and table defines eligibility indexes', function () {
    $subscribed = NewsletterSubscriber::create([
        'email' => 'sub-ok-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now(),
    ]);

    $unsubscribed = NewsletterSubscriber::create([
        'email' => 'sub-unsub-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now()->subDay(),
    ]);
    $unsubscribed->status = NewsletterSubscriber::STATUS_UNSUBSCRIBED;
    $unsubscribed->unsubscribed_at = now();
    $unsubscribed->save();

    $bounced = NewsletterSubscriber::create([
        'email' => 'sub-bounce-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now()->subDays(2),
    ]);
    $bounced->status = NewsletterSubscriber::STATUS_BOUNCED;
    $bounced->bounced_at = now();
    $bounced->save();

    $eligibleIds = NewsletterSubscriber::query()
        ->whereIn('id', [$subscribed->id, $unsubscribed->id, $bounced->id])
        ->subscribed()
        ->pluck('id')
        ->all();

    expect($eligibleIds)->toBe([$subscribed->id]);

    $indexes = collect(Schema::getIndexes('newsletter_subscribers'));

    $hasUniqueUnsubscribeToken = $indexes->contains(
        fn (array $index): bool => $index['columns'] === ['unsubscribe_token'] && ($index['unique'] ?? false) === true
    );
    $hasStatusIdComposite = $indexes->contains(
        fn (array $index): bool => $index['columns'] === ['status', 'id']
    );

    expect($hasUniqueUnsubscribeToken)->toBeTrue()
        ->and($hasStatusIdComposite)->toBeTrue();
});

test('daily campaign, delivery, and admin notification use HasPublicToken, guard public_token, and reject numeric route binding', function () {
    $subscriber = NewsletterSubscriber::create([
        'email' => 'token-sub-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now(),
    ]);

    $campaign = new DailyCampaign([
        'campaign_date' => '2026-12-16',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_PENDING,
        'subject' => 'Daily Picks',
        'rendered_html' => '<p>HTML</p>',
        'rendered_text' => 'Text',
        'public_token' => 'spoofed-campaign-token',
    ]);
    expect($campaign->public_token)->toBeNull();
    $campaign->save();

    $delivery = new DailyCampaignDelivery([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $subscriber->id,
        'recipient_email' => $subscriber->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
        'public_token' => 'spoofed-delivery-token',
    ]);
    expect($delivery->public_token)->toBeNull();
    $delivery->save();

    $notification = new AdminNotification([
        'type' => 'campaign.completed',
        'title' => 'Daily Campaign Finished',
        'message' => 'Sent 1 of 1 emails.',
        'data' => ['sent_count' => 1],
        'public_token' => 'spoofed-notification-token',
    ]);
    expect($notification->public_token)->toBeNull();
    $notification->save();

    foreach ([$campaign, $delivery, $notification] as $model) {
        expect($model->public_token)->toMatch('/^[A-Za-z0-9]{24}$/')
            ->and($model->getRouteKeyName())->toBe('public_token')
            ->and($model->resolveRouteBinding((string) $model->id))->toBeNull()
            ->and($model->resolveRouteBinding($model->public_token)?->id)->toBe($model->id);
    }

    foreach (['daily_campaigns', 'daily_campaign_deliveries', 'admin_notifications'] as $table) {
        $hasUniquePublicToken = collect(Schema::getIndexes($table))
            ->contains(fn (array $index): bool => $index['columns'] === ['public_token'] && ($index['unique'] ?? false) === true);

        expect($hasUniquePublicToken)->toBeTrue();
    }
});

test('daily campaign enforces unique unique_daily_key for daily runs while allowing multiple test runs with null key', function () {
    $dailyDate = '2026-12-16';
    $dailyKey = 'daily:'.$dailyDate;

    $firstDaily = DailyCampaign::create([
        'campaign_date' => $dailyDate,
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => $dailyKey,
        'status' => DailyCampaign::STATUS_PENDING,
        'subject' => 'Daily Campaign',
        'rendered_html' => '<p>Daily</p>',
        'rendered_text' => 'Daily',
    ]);

    expect($firstDaily->unique_daily_key)->toBe($dailyKey);

    expect(fn () => DailyCampaign::create([
        'campaign_date' => $dailyDate,
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => $dailyKey,
        'status' => DailyCampaign::STATUS_PENDING,
        'subject' => 'Duplicate Daily Campaign',
        'rendered_html' => '<p>Dup</p>',
        'rendered_text' => 'Dup',
    ]))->toThrow(UniqueConstraintViolationException::class);

    $testRunOne = DailyCampaign::create([
        'campaign_date' => $dailyDate,
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_PENDING,
        'subject' => 'Test Batch 1',
        'rendered_html' => '<p>Test 1</p>',
        'rendered_text' => 'Test 1',
    ]);

    $testRunTwo = DailyCampaign::create([
        'campaign_date' => $dailyDate,
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_PENDING,
        'subject' => 'Test Batch 2',
        'rendered_html' => '<p>Test 2</p>',
        'rendered_text' => 'Test 2',
    ]);

    expect($testRunOne->id)->not->toBe($testRunTwo->id)
        ->and($testRunOne->unique_daily_key)->toBeNull()
        ->and($testRunTwo->unique_daily_key)->toBeNull();
});

test('daily campaign delivery enforces unique campaign_id and subscriber_id pair and resolves relations', function () {
    $subscriber = NewsletterSubscriber::create([
        'email' => 'unique-deliv-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now(),
    ]);

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-16',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_PENDING,
        'subject' => 'Delivery Uniqueness Test',
        'rendered_html' => '<p>HTML</p>',
        'rendered_text' => 'Text',
    ]);

    $delivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $subscriber->id,
        'recipient_email' => $subscriber->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);

    expect($delivery->campaign->id)->toBe($campaign->id)
        ->and($delivery->subscriber->id)->toBe($subscriber->id)
        ->and($campaign->deliveries()->pluck('id')->all())->toBe([$delivery->id]);

    expect(fn () => DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $subscriber->id,
        'recipient_email' => $subscriber->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

test('public newsletter endpoint re-activates unsubscribed readers and preserves bounced readers', function () {
    $unsubEmail = 'resub-'.uniqid('', true).'@bookboost.test';
    $unsubscribed = NewsletterSubscriber::create([
        'email' => $unsubEmail,
        'subscribed_at' => now()->subDays(10),
    ]);
    $unsubscribed->status = NewsletterSubscriber::STATUS_UNSUBSCRIBED;
    $unsubscribed->unsubscribed_at = now()->subDays(2);
    $unsubscribed->save();

    $resubResponse = $this->postJson('/api/public/newsletter', [
        'email' => strtoupper($unsubEmail),
    ]);

    $resubResponse->assertStatus(200)
        ->assertJson([
            'success' => true,
            'data' => [
                'subscribed' => true,
                'already_subscribed' => false,
                'email' => $unsubEmail,
            ],
            'error' => null,
        ]);

    $unsubscribed->refresh();
    expect($unsubscribed->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED)
        ->and($unsubscribed->unsubscribed_at)->toBeNull()
        ->and($unsubscribed->subscribed_at->greaterThan(now()->subMinute()))->toBeTrue();

    $bouncedEmail = 'bounced-'.uniqid('', true).'@bookboost.test';
    $bouncedAt = now()->subDays(5)->startOfSecond();
    $bounced = NewsletterSubscriber::create([
        'email' => $bouncedEmail,
        'subscribed_at' => now()->subDays(20),
    ]);
    $bounced->status = NewsletterSubscriber::STATUS_BOUNCED;
    $bounced->bounced_at = $bouncedAt;
    $bounced->save();

    $bouncedResponse = $this->postJson('/api/public/newsletter', [
        'email' => $bouncedEmail,
    ]);

    $bouncedResponse->assertStatus(200)
        ->assertJson([
            'success' => true,
            'data' => [
                'subscribed' => true,
                'email' => $bouncedEmail,
            ],
            'error' => null,
        ]);

    $bounced->refresh();
    expect($bounced->status)->toBe(NewsletterSubscriber::STATUS_BOUNCED)
        ->and($bounced->bounced_at?->toISOString())->toBe($bouncedAt->toISOString())
        ->and(NewsletterSubscriber::query()->whereKey($bounced->id)->subscribed()->exists())->toBeFalse();
});

test('subscriber resource exposes status, unsubscribed_at, and bounced_at fields', function () {
    $unsubscribedAt = now()->subDay()->startOfSecond();
    $subscriber = NewsletterSubscriber::create([
        'email' => 'resource-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now()->subDays(3),
    ]);
    $subscriber->status = NewsletterSubscriber::STATUS_UNSUBSCRIBED;
    $subscriber->unsubscribed_at = $unsubscribedAt;
    $subscriber->save();

    $payload = SubscriberResource::make($subscriber->fresh())->resolve();

    expect($payload)->toHaveKeys(['id', 'email', 'status', 'subscribed_at', 'unsubscribed_at', 'bounced_at', 'created_at'])
        ->and($payload['status'])->toBe(NewsletterSubscriber::STATUS_UNSUBSCRIBED)
        ->and($payload['unsubscribed_at'])->toBe($unsubscribedAt->toISOString())
        ->and($payload['bounced_at'])->toBeNull();
});

test('campaign configuration keys and brevo webhook secret config exist with expected defaults', function () {
    expect(config('bookboost.campaigns'))->toBeArray()
        ->and(config('bookboost.campaigns.queue'))->toBe('campaigns')
        ->and(config('bookboost.campaigns.timezone'))->toBe('UTC')
        ->and(config('bookboost.campaigns.schedule_time'))->toBe('00:00')
        ->and(config('bookboost.campaigns.chunk_size'))->toBe(250)
        ->and(config('bookboost.campaigns.rate_limit_per_second'))->toBe(20)
        ->and(config('bookboost.campaigns.rate_limit_throttle_enabled'))->toBeTrue()
        ->and(config('bookboost.campaigns.default_test_limit'))->toBe(10)
        ->and(array_key_exists('webhook_secret', config('services.brevo')))->toBeTrue();
});
