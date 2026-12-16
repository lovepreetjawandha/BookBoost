<?php

namespace App\Actions\Campaigns;

use App\Actions\Campaigns\Concerns\DispatchesCampaignBatch;
use App\Jobs\FinalizeDailyCampaignJob;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\DailyPromotionTemplateRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Idempotently initializes a daily or isolated test promotional campaign, populates
 * chunked delivery rows, and dispatches queued delivery batches on the campaigns queue.
 */
class DispatchDailyPromotionalCampaignAction
{
    use DispatchesCampaignBatch;

    public function __construct(
        private readonly DailyPromotionTemplateRenderer $renderer,
    ) {}

    /**
     * Execute a daily or isolated test campaign dispatch for the given calendar date.
     *
     * @param  list<string>  $testEmails
     */
    public function execute(
        string $campaignDate,
        ?int $limit = null,
        string $runType = DailyCampaign::RUN_TYPE_DAILY,
        array $testEmails = [],
        ?User $actor = null,
        bool $sync = false,
    ): DailyCampaign {
        if (! in_array($runType, [DailyCampaign::RUN_TYPE_DAILY, DailyCampaign::RUN_TYPE_TEST], true)) {
            throw new InvalidArgumentException("Unsupported campaign run type [{$runType}].");
        }

        $normalizedDate = CarbonImmutable::parse($campaignDate)->toDateString();

        $campaign = $runType === DailyCampaign::RUN_TYPE_DAILY
            ? $this->resolveOrCreateDailyCampaign($normalizedDate)
            : $this->createTestCampaign($normalizedDate);

        if ($this->shouldSkipCompletedDailyRun($campaign)) {
            return $campaign;
        }

        $chunkSize = max(1, (int) config('bookboost.campaigns.chunk_size', 250));

        if ($runType === DailyCampaign::RUN_TYPE_TEST) {
            $this->populateTestDeliveries($campaign, $limit, $testEmails, $chunkSize);
        } else {
            $this->populateSubscribedDeliveries($campaign, $limit, $chunkSize);
        }

        $totalEligible = DailyCampaignDelivery::query()
            ->where('campaign_id', $campaign->id)
            ->count();

        $campaign->forceFill([
            'total_eligible' => $totalEligible,
            'status' => DailyCampaign::STATUS_DISPATCHING,
            'started_at' => $campaign->started_at ?? now(),
        ])->save();

        $batchId = $this->dispatchPendingDeliveriesBatch($campaign, $sync);

        if ($batchId === null) {
            app()->call([new FinalizeDailyCampaignJob($campaign->id), 'handle']);

            return $campaign->fresh() ?? $campaign;
        }

        $campaign->forceFill([
            'batch_id' => $batchId,
        ])->save();

        return $campaign->fresh() ?? $campaign;
    }

    private function resolveOrCreateDailyCampaign(string $normalizedDate): DailyCampaign
    {
        $uniqueDailyKey = "daily:{$normalizedDate}";

        $existing = DailyCampaign::query()
            ->where('unique_daily_key', $uniqueDailyKey)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $rendered = $this->renderer->renderStaticTemplates($normalizedDate);

        try {
            return DB::transaction(function () use ($normalizedDate, $uniqueDailyKey, $rendered): DailyCampaign {
                $locked = DailyCampaign::query()
                    ->where('unique_daily_key', $uniqueDailyKey)
                    ->lockForUpdate()
                    ->first();

                if ($locked !== null) {
                    return $locked;
                }

                return DailyCampaign::create([
                    'campaign_date' => $normalizedDate,
                    'run_type' => DailyCampaign::RUN_TYPE_DAILY,
                    'unique_daily_key' => $uniqueDailyKey,
                    'status' => DailyCampaign::STATUS_PENDING,
                    'subject' => $rendered['subject'],
                    'rendered_html' => $rendered['html'],
                    'rendered_text' => $rendered['text'],
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return DailyCampaign::query()
                ->where('unique_daily_key', $uniqueDailyKey)
                ->firstOrFail();
        }
    }

    private function createTestCampaign(string $normalizedDate): DailyCampaign
    {
        $rendered = $this->renderer->renderStaticTemplates($normalizedDate);

        return DailyCampaign::create([
            'campaign_date' => $normalizedDate,
            'run_type' => DailyCampaign::RUN_TYPE_TEST,
            'unique_daily_key' => null,
            'status' => DailyCampaign::STATUS_PENDING,
            'subject' => $rendered['subject'],
            'rendered_html' => $rendered['html'],
            'rendered_text' => $rendered['text'],
        ]);
    }

    private function shouldSkipCompletedDailyRun(DailyCampaign $campaign): bool
    {
        if ($campaign->run_type !== DailyCampaign::RUN_TYPE_DAILY) {
            return false;
        }

        $isTerminalStatus = in_array($campaign->status, [
            DailyCampaign::STATUS_COMPLETED,
            DailyCampaign::STATUS_COMPLETED_WITH_FAILURES,
        ], true);

        if (! $isTerminalStatus) {
            return false;
        }

        return ! DailyCampaignDelivery::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', DailyCampaignDelivery::STATUS_PENDING)
            ->exists();
    }

    /**
     * @param  list<string>  $testEmails
     */
    private function populateTestDeliveries(
        DailyCampaign $campaign,
        ?int $limit,
        array $testEmails,
        int $chunkSize,
    ): void {
        $normalizedEmails = collect($testEmails)
            ->map(static fn (mixed $email): string => strtolower(trim((string) $email)))
            ->filter(static fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values();

        if ($normalizedEmails->isNotEmpty()) {
            $existingByEmail = NewsletterSubscriber::query()
                ->whereIn('email', $normalizedEmails->all())
                ->get()
                ->keyBy('email');

            $targets = [];

            foreach ($normalizedEmails as $email) {
                $subscriber = $existingByEmail->get($email);

                if ($subscriber === null) {
                    $subscriber = $this->createOrFetchSubscriber($email);
                }

                if ($subscriber->status === NewsletterSubscriber::STATUS_BOUNCED) {
                    continue;
                }

                $targets[] = $subscriber;

                if ($limit !== null && $limit > 0 && count($targets) >= $limit) {
                    break;
                }
            }

            foreach (array_chunk($targets, $chunkSize) as $chunk) {
                $this->insertDeliveryChunk($campaign->id, $chunk);
            }

            return;
        }

        $effectiveLimit = ($limit !== null && $limit > 0)
            ? $limit
            : max(1, (int) config('bookboost.campaigns.default_test_limit', 10));

        $this->populateSubscribedDeliveries($campaign, $effectiveLimit, $chunkSize);
    }

    private function createOrFetchSubscriber(string $email): NewsletterSubscriber
    {
        try {
            return NewsletterSubscriber::create([
                'email' => $email,
                'subscribed_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return NewsletterSubscriber::query()
                ->where('email', $email)
                ->firstOrFail();
        }
    }

    private function populateSubscribedDeliveries(
        DailyCampaign $campaign,
        ?int $limit,
        int $chunkSize,
    ): void {
        $processed = 0;

        NewsletterSubscriber::query()
            ->subscribed()
            ->select(['id', 'email'])
            ->chunkById($chunkSize, function (Collection $subscribers) use ($campaign, $limit, &$processed): bool {
                $items = $subscribers->all();

                if ($limit !== null && $limit > 0) {
                    $remaining = $limit - $processed;
                    if ($remaining <= 0) {
                        return false;
                    }

                    if (count($items) > $remaining) {
                        $items = array_slice($items, 0, $remaining);
                    }
                }

                $this->insertDeliveryChunk($campaign->id, $items);
                $processed += count($items);

                if ($limit !== null && $limit > 0 && $processed >= $limit) {
                    return false;
                }

                return true;
            });
    }

    /**
     * @param  array<int, NewsletterSubscriber>  $subscribers
     */
    private function insertDeliveryChunk(int $campaignId, array $subscribers): void
    {
        if ($subscribers === []) {
            return;
        }

        $now = now();
        $rows = [];

        foreach ($subscribers as $subscriber) {
            $rows[] = [
                'public_token' => Str::random(24),
                'campaign_id' => $campaignId,
                'subscriber_id' => $subscriber->id,
                'recipient_email' => $subscriber->email,
                'status' => DailyCampaignDelivery::STATUS_PENDING,
                'attempts' => 0,
                'open_count' => 0,
                'click_count' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('daily_campaign_deliveries')->insertOrIgnore($rows);
    }
}
