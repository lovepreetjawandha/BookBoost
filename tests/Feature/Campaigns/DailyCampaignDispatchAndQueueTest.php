<?php

use App\Actions\Campaigns\DispatchDailyPromotionalCampaignAction;
use App\Actions\Campaigns\RetryFailedCampaignDeliveriesAction;
use App\Jobs\FinalizeDailyCampaignJob;
use App\Jobs\SendAdminCampaignSummaryNotificationJob;
use App\Jobs\SendCampaignDeliveryJob;
use App\Models\AdminActionLog;
use App\Models\AdminNotification;
use App\Models\Book;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\Genre;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\DailyPromotionTemplateRenderer;
use Illuminate\Bus\PendingBatch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

beforeEach(function (): void {
    config()->set('services.brevo.api_key', 'test-brevo-key-campaign');
    config()->set('mail.from.address', 'hello@bookboost.test');
    config()->set('mail.from.name', 'BookBoost');
    config()->set('bookboost.campaigns.rate_limit_throttle_enabled', false);
});

function createPublishedBookForCampaign(): Book
{
    $author = User::factory()->create(['role' => User::ROLE_AUTHOR]);
    $genre = Genre::query()->first() ?? Genre::create([
        'name' => 'Campaign Fiction '.uniqid(),
        'slug' => 'campaign-fiction-'.uniqid(),
        'active' => true,
    ]);

    return Book::create([
        'user_id' => $author->id,
        'genre_id' => $genre->id,
        'title' => 'Midnight Reads '.uniqid(),
        'description' => 'An engaging novel featured in today\'s BookBoost campaign.',
        'price' => '4.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);
}

function createSubscriberWithStatus(string $emailPrefix, string $status): NewsletterSubscriber
{
    $subscriber = NewsletterSubscriber::create([
        'email' => $emailPrefix.'-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now()->subDays(2),
    ]);

    if ($status !== NewsletterSubscriber::STATUS_SUBSCRIBED) {
        $subscriber->status = $status;
        if ($status === NewsletterSubscriber::STATUS_UNSUBSCRIBED) {
            $subscriber->unsubscribed_at = now()->subDay();
        }
        if ($status === NewsletterSubscriber::STATUS_BOUNCED) {
            $subscriber->bounced_at = now()->subDay();
        }
        $subscriber->save();
    }

    return $subscriber->fresh();
}

test('daily campaign dispatch creates unique_daily_key, skips unsubscribed and bounced readers, chunks cleanly, and dispatches Bus batch on campaigns queue', function () {
    createPublishedBookForCampaign();
    config()->set('bookboost.campaigns.chunk_size', 2);

    $eligible1 = createSubscriberWithStatus('elig1', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $eligible2 = createSubscriberWithStatus('elig2', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $eligible3 = createSubscriberWithStatus('elig3', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $unsubscribed = createSubscriberWithStatus('unsub', NewsletterSubscriber::STATUS_UNSUBSCRIBED);
    $bounced = createSubscriberWithStatus('bounced', NewsletterSubscriber::STATUS_BOUNCED);

    Bus::fake();

    $campaign = app(DispatchDailyPromotionalCampaignAction::class)->execute('2026-12-16');

    expect($campaign->run_type)->toBe(DailyCampaign::RUN_TYPE_DAILY)
        ->and($campaign->unique_daily_key)->toBe('daily:2026-12-16')
        ->and($campaign->status)->toBe(DailyCampaign::STATUS_DISPATCHING)
        ->and($campaign->started_at)->not->toBeNull()
        ->and($campaign->batch_id)->not->toBeNull();

    $deliveries = DailyCampaignDelivery::query()
        ->where('campaign_id', $campaign->id)
        ->get();

    expect($deliveries->pluck('subscriber_id')->all())
        ->toContain($eligible1->id, $eligible2->id, $eligible3->id)
        ->not->toContain($unsubscribed->id, $bounced->id);

    Bus::assertBatched(function (PendingBatch $batch) use ($campaign, $eligible1, $eligible2, $eligible3): bool {
        $deliveryIds = DailyCampaignDelivery::query()
            ->where('campaign_id', $campaign->id)
            ->whereIn('subscriber_id', [$eligible1->id, $eligible2->id, $eligible3->id])
            ->pluck('id')
            ->all();

        $jobDeliveryIds = $batch->jobs
            ->filter(fn (object $job): bool => $job instanceof SendCampaignDeliveryJob)
            ->map(fn (SendCampaignDeliveryJob $job): int => $job->deliveryId)
            ->all();

        return $batch->connection() === 'redis'
            && $batch->queue() === 'campaigns'
            && $batch->allowsFailures()
            && count(array_diff($deliveryIds, $jobDeliveryIds)) === 0;
    });
});

test('repeated daily dispatch on the same date is idempotent and preserves sent deliveries and completed status', function () {
    createPublishedBookForCampaign();
    $sub1 = createSubscriberWithStatus('idem1', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $sub2 = createSubscriberWithStatus('idem2', NewsletterSubscriber::STATUS_SUBSCRIBED);

    Bus::fake();

    $action = app(DispatchDailyPromotionalCampaignAction::class);
    $first = $action->execute('2026-12-18');

    $delivery1 = DailyCampaignDelivery::query()
        ->where('campaign_id', $first->id)
        ->where('subscriber_id', $sub1->id)
        ->firstOrFail();

    $sentAt = now()->subMinutes(5)->startOfSecond();
    $delivery1->forceFill([
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'sent_at' => $sentAt,
        'brevo_message_id' => '<already-sent@brevo.test>',
        'attempts' => 1,
    ])->save();

    $second = $action->execute('2026-12-18');

    expect($second->id)->toBe($first->id)
        ->and(DailyCampaign::query()->where('unique_daily_key', 'daily:2026-12-18')->count())->toBe(1)
        ->and(DailyCampaignDelivery::query()->where('campaign_id', $first->id)->where('subscriber_id', $sub1->id)->count())->toBe(1)
        ->and(DailyCampaignDelivery::query()->where('campaign_id', $first->id)->where('subscriber_id', $sub2->id)->count())->toBe(1);

    $delivery1->refresh();
    expect($delivery1->status)->toBe(DailyCampaignDelivery::STATUS_SENT)
        ->and($delivery1->brevo_message_id)->toBe('<already-sent@brevo.test>')
        ->and($delivery1->sent_at?->toISOString())->toBe($sentAt->toISOString());

    // Mark remaining delivery sent and finalize campaign as completed; subsequent dispatch skips Bus::batch entirely.
    DailyCampaignDelivery::query()
        ->where('campaign_id', $first->id)
        ->where('status', DailyCampaignDelivery::STATUS_PENDING)
        ->update(['status' => DailyCampaignDelivery::STATUS_SENT, 'sent_at' => now()]);

    $first->forceFill(['status' => DailyCampaign::STATUS_COMPLETED, 'completed_at' => now()])->save();

    Bus::fake();
    $third = $action->execute('2026-12-18');

    expect($third->id)->toBe($first->id)
        ->and($third->status)->toBe(DailyCampaign::STATUS_COMPLETED);
    Bus::assertBatchCount(0);
});

test('test campaign runs use null unique_daily_key, skip bounced emails, respect limits, and never block daily run', function () {
    createPublishedBookForCampaign();
    $existingBounced = createSubscriberWithStatus('test-bounce', NewsletterSubscriber::STATUS_BOUNCED);
    $existingValid = createSubscriberWithStatus('test-valid', NewsletterSubscriber::STATUS_SUBSCRIBED);

    Bus::fake();

    $action = app(DispatchDailyPromotionalCampaignAction::class);

    $testRun1 = $action->execute(
        campaignDate: '2026-12-19',
        limit: null,
        runType: DailyCampaign::RUN_TYPE_TEST,
        testEmails: [
            'NEW-READER@BOOKBOOST.TEST',
            $existingValid->email,
            $existingBounced->email,
            'not-an-email',
        ],
    );

    $testRun2 = $action->execute(
        campaignDate: '2026-12-19',
        limit: 1,
        runType: DailyCampaign::RUN_TYPE_TEST,
    );

    $dailyRun = $action->execute(
        campaignDate: '2026-12-19',
        runType: DailyCampaign::RUN_TYPE_DAILY,
    );

    expect($testRun1->run_type)->toBe(DailyCampaign::RUN_TYPE_TEST)
        ->and($testRun1->unique_daily_key)->toBeNull()
        ->and($testRun1->total_eligible)->toBe(2)
        ->and($testRun1->deliveries()->pluck('recipient_email')->all())
        ->toEqualCanonicalizing(['new-reader@bookboost.test', $existingValid->email])
        ->and($testRun2->id)->not->toBe($testRun1->id)
        ->and($testRun2->unique_daily_key)->toBeNull()
        ->and($testRun2->total_eligible)->toBe(1)
        ->and($dailyRun->id)->not->toBe($testRun1->id)
        ->and($dailyRun->unique_daily_key)->toBe('daily:2026-12-19');
});

test('SendCampaignDeliveryJob atomic claim prevents duplicate Brevo calls on repeated execution', function () {
    createPublishedBookForCampaign();
    $subscriber = createSubscriberWithStatus('atomic', NewsletterSubscriber::STATUS_SUBSCRIBED);

    $templates = app(DailyPromotionTemplateRenderer::class)->renderStaticTemplates('2026-12-20');
    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-20',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_DISPATCHING,
        'subject' => $templates['subject'],
        'rendered_html' => $templates['html'],
        'rendered_text' => $templates['text'],
        'total_eligible' => 1,
    ]);

    $delivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $subscriber->id,
        'recipient_email' => $subscriber->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);

    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<atomic-1@brevo.test>'], 201),
    ]);

    $job = new SendCampaignDeliveryJob($delivery->id);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    Http::assertSentCount(1);

    $delivery->refresh();
    $campaign->refresh();

    expect($delivery->status)->toBe(DailyCampaignDelivery::STATUS_SENT)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->brevo_message_id)->toBe('<atomic-1@brevo.test>')
        ->and($delivery->sent_at)->not->toBeNull()
        ->and($campaign->sent_count)->toBe(1);
});

test('SendCampaignDeliveryJob classifies 429/5xx/ConnectionException as retryable, 400 as bounce, and 401/403 as permanent without blacklisting', function () {
    createPublishedBookForCampaign();
    $templates = app(DailyPromotionTemplateRenderer::class)->renderStaticTemplates('2026-12-21');

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-21',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_DISPATCHING,
        'subject' => $templates['subject'],
        'rendered_html' => $templates['html'],
        'rendered_text' => $templates['text'],
        'total_eligible' => 4,
    ]);

    $transientSub = createSubscriberWithStatus('transient', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $connSub = createSubscriberWithStatus('conn', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $bounceSub = createSubscriberWithStatus('bounce400', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $authSub = createSubscriberWithStatus('perm401', NewsletterSubscriber::STATUS_SUBSCRIBED);

    $transientDelivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $transientSub->id,
        'recipient_email' => $transientSub->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);
    $connDelivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $connSub->id,
        'recipient_email' => $connSub->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);
    $bounceDelivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $bounceSub->id,
        'recipient_email' => $bounceSub->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);
    $authDelivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $authSub->id,
        'recipient_email' => $authSub->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);

    // 1. 429 transient error resets delivery back to pending for retry (attempt 1 of 5)
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['message' => 'Rate limited'], 429),
    ]);
    app()->call([new SendCampaignDeliveryJob($transientDelivery->id), 'handle']);

    $transientDelivery->refresh();
    $transientSub->refresh();
    expect($transientDelivery->status)->toBe(DailyCampaignDelivery::STATUS_PENDING)
        ->and($transientDelivery->attempts)->toBe(1)
        ->and($transientDelivery->error_message)->toContain('429')
        ->and($transientSub->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED);

    // Exhaust transient attempts (simulate attempt 5) -> marks failed without blacklisting subscriber
    $transientDelivery->forceFill(['attempts' => 4])->save();
    app()->call([new SendCampaignDeliveryJob($transientDelivery->id), 'handle']);
    $transientDelivery->refresh();
    $transientSub->refresh();
    expect($transientDelivery->status)->toBe(DailyCampaignDelivery::STATUS_FAILED)
        ->and($transientDelivery->attempts)->toBe(5)
        ->and($transientDelivery->failed_at)->not->toBeNull()
        ->and($transientSub->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED);

    // 2. ConnectionException resets back to pending on first attempt
    Http::swap(new Factory);
    Http::fake(function (): void {
        throw new ConnectionException('Socket timeout');
    });
    app()->call([new SendCampaignDeliveryJob($connDelivery->id), 'handle']);
    $connDelivery->refresh();
    expect($connDelivery->status)->toBe(DailyCampaignDelivery::STATUS_PENDING)
        ->and($connDelivery->attempts)->toBe(1)
        ->and($connSub->fresh()->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED);

    // 3. 400 recipient bounce marks delivery failed + bounced_at and marks subscriber bounced
    Http::swap(new Factory);
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['code' => 'invalid_parameter', 'message' => 'Email blocked'], 400),
    ]);
    app()->call([new SendCampaignDeliveryJob($bounceDelivery->id), 'handle']);
    $bounceDelivery->refresh();
    $bounceSub->refresh();
    expect($bounceDelivery->status)->toBe(DailyCampaignDelivery::STATUS_FAILED)
        ->and($bounceDelivery->bounced_at)->not->toBeNull()
        ->and($bounceSub->status)->toBe(NewsletterSubscriber::STATUS_BOUNCED)
        ->and($bounceSub->bounced_at)->not->toBeNull();

    // 4. 401 auth failure marks delivery failed immediately WITHOUT blacklisting subscriber
    Http::swap(new Factory);
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['message' => 'Key not found'], 401),
    ]);
    app()->call([new SendCampaignDeliveryJob($authDelivery->id), 'handle']);
    $authDelivery->refresh();
    $authSub->refresh();
    expect($authDelivery->status)->toBe(DailyCampaignDelivery::STATUS_FAILED)
        ->and($authDelivery->bounced_at)->toBeNull()
        ->and($authSub->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED);

    $campaign->refresh();
    expect($campaign->failed_count)->toBe(3)
        ->and($campaign->bounced_count)->toBe(1);
});

test('FinalizeDailyCampaignJob recomputes counts under lockForUpdate, creates one AdminNotification, emails all admins via Brevo, and is idempotent', function () {
    $admin1 = User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => 'Admin One']);
    $admin2 = User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => 'Admin Two']);
    $author = User::factory()->create(['role' => User::ROLE_AUTHOR]);

    $sub1 = createSubscriberWithStatus('fin1', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $sub2 = createSubscriberWithStatus('fin2', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $sub3 = createSubscriberWithStatus('fin3', NewsletterSubscriber::STATUS_BOUNCED);

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-22',
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => 'daily:2026-12-22',
        'status' => DailyCampaign::STATUS_DISPATCHING,
        'subject' => 'Daily Picks — Dec 22, 2026',
        'rendered_html' => '<p>HTML</p>',
        'rendered_text' => 'Text',
        'total_eligible' => 0,
    ]);

    DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $sub1->id,
        'recipient_email' => $sub1->email,
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'sent_at' => now(),
        'opened_at' => now(),
        'open_count' => 1,
        'clicked_at' => now(),
        'click_count' => 1,
        'proceeded_at' => now(),
    ]);

    DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $sub2->id,
        'recipient_email' => $sub2->email,
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'sent_at' => now(),
    ]);

    DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $sub3->id,
        'recipient_email' => $sub3->email,
        'status' => DailyCampaignDelivery::STATUS_FAILED,
        'failed_at' => now(),
        'bounced_at' => now(),
        'error_message' => 'Hard bounce',
    ]);

    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<summary@brevo.test>'], 201),
    ]);

    Queue::fake();
    app()->call([new FinalizeDailyCampaignJob($campaign->id), 'handle']);

    // Idempotent second run must not create duplicate notifications or dispatch another email job
    app()->call([new FinalizeDailyCampaignJob($campaign->id), 'handle']);

    Queue::assertPushed(SendAdminCampaignSummaryNotificationJob::class, 1);
    Queue::assertPushed(SendAdminCampaignSummaryNotificationJob::class, function (SendAdminCampaignSummaryNotificationJob $job) use ($campaign): bool {
        return $job->campaignId === $campaign->id && $job->queue === 'default';
    });

    $campaign->refresh();
    expect($campaign->status)->toBe(DailyCampaign::STATUS_COMPLETED_WITH_FAILURES)
        ->and($campaign->total_eligible)->toBe(3)
        ->and($campaign->sent_count)->toBe(2)
        ->and($campaign->failed_count)->toBe(1)
        ->and($campaign->opened_count)->toBe(1)
        ->and($campaign->clicked_count)->toBe(1)
        ->and($campaign->proceeded_count)->toBe(1)
        ->and($campaign->bounced_count)->toBe(1)
        ->and($campaign->completed_at)->not->toBeNull()
        ->and($campaign->summary_notified_at)->not->toBeNull();

    $notifications = AdminNotification::query()
        ->where('type', AdminNotification::TYPE_CAMPAIGN_COMPLETED)
        ->where('data->campaign_token', $campaign->public_token)
        ->get();

    expect($notifications)->toHaveCount(1);

    // Now run the summary email job and verify all admins (and not authors) are emailed
    app()->call([new SendAdminCampaignSummaryNotificationJob($campaign->id), 'handle']);

    $adminCount = User::query()->where('role', User::ROLE_ADMIN)->count();
    Http::assertSentCount($adminCount);
    Http::assertSent(fn (Request $request): bool => ($request->data()['to'][0]['email'] ?? null) === $admin1->email);
    Http::assertSent(fn (Request $request): bool => ($request->data()['to'][0]['email'] ?? null) === $admin2->email);
    Http::assertNotSent(fn (Request $request): bool => ($request->data()['to'][0]['email'] ?? null) === $author->email);
});

test('RetryFailedCampaignDeliveriesAction resets only failed deliveries, logs AdminActionLog, and dispatches campaigns batch', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $sentSub = createSubscriberWithStatus('retry-sent', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $failedSub = createSubscriberWithStatus('retry-fail', NewsletterSubscriber::STATUS_SUBSCRIBED);

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-23',
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => 'daily:2026-12-23',
        'status' => DailyCampaign::STATUS_COMPLETED_WITH_FAILURES,
        'subject' => 'Daily Picks — Dec 23, 2026',
        'rendered_html' => '<p>HTML</p>',
        'rendered_text' => 'Text',
        'total_eligible' => 2,
        'sent_count' => 1,
        'failed_count' => 1,
        'completed_at' => now()->subMinute(),
    ]);

    $sentDelivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $sentSub->id,
        'recipient_email' => $sentSub->email,
        'status' => DailyCampaignDelivery::STATUS_SENT,
        'sent_at' => now()->subMinute(),
        'attempts' => 1,
        'brevo_message_id' => '<ok@brevo.test>',
    ]);

    $failedDelivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $failedSub->id,
        'recipient_email' => $failedSub->email,
        'status' => DailyCampaignDelivery::STATUS_FAILED,
        'failed_at' => now()->subMinute(),
        'attempts' => 2,
        'error_message' => 'Brevo 401 unauthorized',
    ]);

    Bus::fake();

    $requeued = app(RetryFailedCampaignDeliveriesAction::class)->execute($campaign, $admin, '127.0.0.1');

    expect($requeued)->toBe(1);

    $sentDelivery->refresh();
    $failedDelivery->refresh();
    $campaign->refresh();

    expect($sentDelivery->status)->toBe(DailyCampaignDelivery::STATUS_SENT)
        ->and($failedDelivery->status)->toBe(DailyCampaignDelivery::STATUS_PENDING)
        ->and($failedDelivery->attempts)->toBe(2)
        ->and($failedDelivery->failed_at)->toBeNull()
        ->and($failedDelivery->error_message)->toBeNull()
        ->and($campaign->status)->toBe(DailyCampaign::STATUS_DISPATCHING)
        ->and($campaign->failed_count)->toBe(0);

    $log = AdminActionLog::query()
        ->where('admin_id', $admin->id)
        ->where('target_type', DailyCampaign::class)
        ->where('target_id', $campaign->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->ip_address)->toBe('127.0.0.1');

    Bus::assertBatched(function (PendingBatch $batch) use ($failedDelivery, $sentDelivery): bool {
        $ids = $batch->jobs->map(fn (SendCampaignDeliveryJob $job): int => $job->deliveryId)->all();

        return $batch->connection() === 'redis'
            && $batch->queue() === 'campaigns'
            && $ids === [$failedDelivery->id]
            && ! in_array($sentDelivery->id, $ids, true);
    });
});

test('campaigns:send-daily command dispatches campaigns and schedule:list registers midnight 00:00 schedule', function () {
    createPublishedBookForCampaign();
    createSubscriberWithStatus('cmd1', NewsletterSubscriber::STATUS_SUBSCRIBED);
    createSubscriberWithStatus('cmd2', NewsletterSubscriber::STATUS_SUBSCRIBED);

    Bus::fake();

    $this->artisan('campaigns:send-daily', [
        '--date' => '2026-12-24',
        '--limit' => '1',
        '--test' => true,
    ])->assertSuccessful();

    $testCampaign = DailyCampaign::query()
        ->whereDate('campaign_date', '2026-12-24')
        ->where('run_type', DailyCampaign::RUN_TYPE_TEST)
        ->first();

    expect($testCampaign)->not->toBeNull()
        ->and($testCampaign->total_eligible)->toBe(1)
        ->and($testCampaign->unique_daily_key)->toBeNull();

    Artisan::call('schedule:list');
    $scheduleOutput = Artisan::output();

    expect($scheduleOutput)->toContain('campaigns:send-daily')
        ->and($scheduleOutput)->toContain('0 0 * * *');
});

test('real Redis DB 1 campaigns queue accepts, sizes, and executes SendCampaignDeliveryJob cleanly without touching DB 0', function () {
    createPublishedBookForCampaign();
    $subscriber = createSubscriberWithStatus('real-redis', NewsletterSubscriber::STATUS_SUBSCRIBED);

    $templates = app(DailyPromotionTemplateRenderer::class)->renderStaticTemplates('2026-12-25');
    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-25',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_DISPATCHING,
        'subject' => $templates['subject'],
        'rendered_html' => $templates['html'],
        'rendered_text' => $templates['text'],
        'total_eligible' => 1,
    ]);

    $delivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $subscriber->id,
        'recipient_email' => $subscriber->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);

    $queueName = (string) config('bookboost.campaigns.queue', 'campaigns');
    $redis = Redis::connection('default');
    $redisQueueKeys = [
        "queues:{$queueName}",
        "queues:{$queueName}:delayed",
        "queues:{$queueName}:reserved",
        "queues:{$queueName}:notify",
    ];
    $redis->del($redisQueueKeys);

    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<real-redis@brevo.test>'], 201),
    ]);

    try {
        expect((int) config('database.redis.default.database'))->toBe(1)
            ->and((int) $redis->llen("queues:{$queueName}"))->toBe(0);

        SendCampaignDeliveryJob::dispatch($delivery->id)
            ->onConnection('redis')
            ->onQueue($queueName);

        expect((int) $redis->llen("queues:{$queueName}"))->toBe(1)
            ->and(Queue::connection('redis')->size($queueName))->toBe(1);

        $this->artisan('queue:work', [
            'connection' => 'redis',
            '--queue' => $queueName,
            '--once' => true,
            '--stop-when-empty' => true,
        ])->assertSuccessful();

        expect((int) $redis->llen("queues:{$queueName}"))->toBe(0);

        $delivery->refresh();
        $campaign->refresh();

        expect($delivery->status)->toBe(DailyCampaignDelivery::STATUS_SENT)
            ->and($delivery->brevo_message_id)->toBe('<real-redis@brevo.test>')
            ->and($campaign->sent_count)->toBe(1);

        Http::assertSentCount(1);
    } finally {
        $redis->del($redisQueueKeys);
    }
});

test('dispatching with zero eligible subscribers immediately finalizes campaign without leaving it stuck dispatching', function () {
    createPublishedBookForCampaign();
    NewsletterSubscriber::query()->update([
        'status' => NewsletterSubscriber::STATUS_UNSUBSCRIBED,
        'unsubscribed_at' => now(),
    ]);

    Queue::fake();

    $campaign = app(DispatchDailyPromotionalCampaignAction::class)->execute('2026-12-26');

    expect($campaign->status)->toBe(DailyCampaign::STATUS_COMPLETED)
        ->and($campaign->total_eligible)->toBe(0)
        ->and($campaign->sent_count)->toBe(0)
        ->and($campaign->completed_at)->not->toBeNull()
        ->and($campaign->summary_notified_at)->not->toBeNull();

    Queue::assertPushed(SendAdminCampaignSummaryNotificationJob::class, 1);
});

test('SendCampaignDeliveryJob exits early when batch is cancelled and skips newly unsubscribed readers on daily runs', function () {
    createPublishedBookForCampaign();
    $templates = app(DailyPromotionTemplateRenderer::class)->renderStaticTemplates('2026-12-27');

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-27',
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => 'daily:2026-12-27',
        'status' => DailyCampaign::STATUS_DISPATCHING,
        'subject' => $templates['subject'],
        'rendered_html' => $templates['html'],
        'rendered_text' => $templates['text'],
        'total_eligible' => 2,
    ]);

    $sub1 = createSubscriberWithStatus('cancel-sub', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $sub2 = createSubscriberWithStatus('late-unsub', NewsletterSubscriber::STATUS_UNSUBSCRIBED);

    $cancelledDelivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $sub1->id,
        'recipient_email' => $sub1->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);

    $unsubDelivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $sub2->id,
        'recipient_email' => $sub2->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);

    Http::fake();

    [$cancelledJob] = (new SendCampaignDeliveryJob($cancelledDelivery->id))
        ->withFakeBatch(cancelledAt: now()->toImmutable());
    app()->call([$cancelledJob, 'handle']);

    $cancelledDelivery->refresh();
    expect($cancelledDelivery->status)->toBe(DailyCampaignDelivery::STATUS_PENDING)
        ->and($cancelledDelivery->attempts)->toBe(0);

    app()->call([new SendCampaignDeliveryJob($unsubDelivery->id), 'handle']);

    $unsubDelivery->refresh();
    expect($unsubDelivery->status)->toBe(DailyCampaignDelivery::STATUS_FAILED)
        ->and($unsubDelivery->error_message)->toContain('unsubscribed');

    Http::assertNothingSent();
});

test('SendCampaignDeliveryJob enforces Redis::throttle cleanly on test Redis DB 1 without throwing on release', function () {
    config()->set('bookboost.campaigns.rate_limit_throttle_enabled', true);
    config()->set('bookboost.campaigns.rate_limit_per_second', 1);

    createPublishedBookForCampaign();
    $templates = app(DailyPromotionTemplateRenderer::class)->renderStaticTemplates('2026-12-28');

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-28',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_DISPATCHING,
        'subject' => $templates['subject'],
        'rendered_html' => $templates['html'],
        'rendered_text' => $templates['text'],
        'total_eligible' => 2,
    ]);

    $sub1 = createSubscriberWithStatus('thr1', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $sub2 = createSubscriberWithStatus('thr2', NewsletterSubscriber::STATUS_SUBSCRIBED);

    $d1 = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $sub1->id,
        'recipient_email' => $sub1->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);
    $d2 = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $sub2->id,
        'recipient_email' => $sub2->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);

    $redis = Redis::connection('default');
    $redis->del(['brevo-campaign']);

    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<throttled@brevo.test>'], 201),
    ]);

    try {
        // Align away from the end of a 1-second boundary so both calls land in the same limiter window.
        while (microtime(true) - floor(microtime(true)) > 0.7) {
            usleep(50000);
        }

        app()->call([new SendCampaignDeliveryJob($d1->id), 'handle']);
        app()->call([new SendCampaignDeliveryJob($d2->id), 'handle']);

        expect($d1->fresh()->status)->toBe(DailyCampaignDelivery::STATUS_SENT)
            ->and($d2->fresh()->status)->toBe(DailyCampaignDelivery::STATUS_PENDING);

        Http::assertSentCount(1);
    } finally {
        $redis->del(['brevo-campaign']);
    }
});

test('SendCampaignDeliveryJob allows >6 Redis::throttle releases without MaxAttemptsExceededException, preserves MAX_TRANSIENT_ATTEMPTS, and failed() marks orphaned rows failed', function () {
    config()->set('bookboost.campaigns.rate_limit_throttle_enabled', true);
    config()->set('bookboost.campaigns.rate_limit_per_second', 1);

    createPublishedBookForCampaign();
    $templates = app(DailyPromotionTemplateRenderer::class)->renderStaticTemplates('2026-12-30');

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-30',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_DISPATCHING,
        'subject' => $templates['subject'],
        'rendered_html' => $templates['html'],
        'rendered_text' => $templates['text'],
        'total_eligible' => 2,
    ]);

    $sub = createSubscriberWithStatus('throttle-many', NewsletterSubscriber::STATUS_SUBSCRIBED);
    $orphanSub = createSubscriberWithStatus('orphan-fail', NewsletterSubscriber::STATUS_SUBSCRIBED);

    $delivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $sub->id,
        'recipient_email' => $sub->email,
        'status' => DailyCampaignDelivery::STATUS_PENDING,
    ]);

    $orphanDelivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $orphanSub->id,
        'recipient_email' => $orphanSub->email,
        'status' => DailyCampaignDelivery::STATUS_PROCESSING,
    ]);

    $queueName = (string) config('bookboost.campaigns.queue', 'campaigns');
    $redis = Redis::connection('default');
    $redisQueueKeys = [
        "queues:{$queueName}",
        "queues:{$queueName}:delayed",
        "queues:{$queueName}:reserved",
        "queues:{$queueName}:notify",
        'brevo-campaign',
    ];
    $redis->del($redisQueueKeys);

    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['message' => 'Service unavailable'], 503),
    ]);

    $migrateDelayedToReady = static function () use ($redis, $queueName): void {
        $delayed = $redis->zrange("queues:{$queueName}:delayed", 0, -1);
        $redis->del(["queues:{$queueName}:delayed"]);
        foreach ($delayed as $payload) {
            $redis->rpush("queues:{$queueName}", [$payload]);
        }
    };

    try {
        SendCampaignDeliveryJob::dispatch($delivery->id)
            ->onConnection('redis')
            ->onQueue($queueName);

        $initialFailedJobs = DB::table('failed_jobs')->count();

        // Simulate 7 consecutive Redis::throttle releases (> old $tries = 5).
        for ($release = 1; $release <= 7; $release++) {
            $redis->hmset('brevo-campaign', [
                'start' => time() - 1,
                'end' => time() + 5,
                'count' => 1,
            ]);
            $redis->expire('brevo-campaign', 10);

            $this->artisan('queue:work', [
                'connection' => 'redis',
                '--queue' => $queueName,
                '--once' => true,
                '--stop-when-empty' => true,
            ])->assertSuccessful();

            $migrateDelayedToReady();

            $delivery->refresh();
            expect($delivery->attempts)->toBe(0)
                ->and($delivery->status)->toBe(DailyCampaignDelivery::STATUS_PENDING);
        }

        expect(DB::table('failed_jobs')->count())->toBe($initialFailedJobs);
        Http::assertNothingSent();

        // Lift throttle and verify all 5 Brevo transient 503 attempts still run cleanly before failing.
        $redis->del(['brevo-campaign']);
        config()->set('bookboost.campaigns.rate_limit_throttle_enabled', false);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->artisan('queue:work', [
                'connection' => 'redis',
                '--queue' => $queueName,
                '--once' => true,
                '--stop-when-empty' => true,
            ])->assertSuccessful();

            $migrateDelayedToReady();

            $delivery->refresh();
            expect($delivery->attempts)->toBe($attempt)
                ->and($delivery->status)->toBe(DailyCampaignDelivery::STATUS_PENDING);
        }

        // 5th transient attempt exhausts MAX_TRANSIENT_ATTEMPTS and transitions cleanly to failed without blacklisting subscriber.
        $this->artisan('queue:work', [
            'connection' => 'redis',
            '--queue' => $queueName,
            '--once' => true,
            '--stop-when-empty' => true,
        ])->assertSuccessful();

        $delivery->refresh();
        $sub->refresh();
        $campaign->refresh();

        expect($delivery->attempts)->toBe(SendCampaignDeliveryJob::MAX_TRANSIENT_ATTEMPTS)
            ->and($delivery->status)->toBe(DailyCampaignDelivery::STATUS_FAILED)
            ->and($delivery->failed_at)->not->toBeNull()
            ->and($sub->status)->toBe(NewsletterSubscriber::STATUS_SUBSCRIBED)
            ->and($campaign->failed_count)->toBe(1);

        Http::assertSentCount(5);

        // Verify failed() hook marks orphaned processing/pending rows failed and is idempotent on already-failed rows.
        $orphanJob = new SendCampaignDeliveryJob($orphanDelivery->id);
        $orphanJob->failed(new RuntimeException('Worker timeout or retryUntil exceeded'));
        $orphanJob->failed(new RuntimeException('Duplicate failed hook call'));

        $orphanDelivery->refresh();
        $campaign->refresh();

        expect($orphanDelivery->status)->toBe(DailyCampaignDelivery::STATUS_FAILED)
            ->and($orphanDelivery->failed_at)->not->toBeNull()
            ->and($orphanDelivery->error_message)->toContain('Worker timeout')
            ->and($campaign->failed_count)->toBe(2);
    } finally {
        $redis->del($redisQueueKeys);
    }
});

test('Bus::batch finally closure serializes cleanly without capturing $this when dispatching on real Redis', function () {
    createPublishedBookForCampaign();
    createSubscriberWithStatus('batch-serial', NewsletterSubscriber::STATUS_SUBSCRIBED);

    $queueName = (string) config('bookboost.campaigns.queue', 'campaigns');
    $redis = Redis::connection('default');
    $redisQueueKeys = [
        "queues:{$queueName}",
        "queues:{$queueName}:delayed",
        "queues:{$queueName}:reserved",
        "queues:{$queueName}:notify",
    ];
    $redis->del($redisQueueKeys);

    try {
        $campaign = app(DispatchDailyPromotionalCampaignAction::class)->execute(
            campaignDate: '2026-12-29',
            limit: 1,
            runType: DailyCampaign::RUN_TYPE_TEST,
        );

        expect($campaign->batch_id)->not->toBeNull();

        $batchRow = DB::table('job_batches')->where('id', $campaign->batch_id)->first();
        expect($batchRow)->not->toBeNull()
            ->and($batchRow->total_jobs)->toBe(1);
    } finally {
        $redis->del($redisQueueKeys);
    }
});
