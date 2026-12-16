<?php

namespace App\Jobs;

use App\Exceptions\BrevoDeliveryException;
use App\Exceptions\BrevoPermanentException;
use App\Exceptions\BrevoRecipientBounceException;
use App\Exceptions\BrevoTransientException;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\NewsletterSubscriber;
use App\Services\BrevoMailerService;
use App\Services\DailyPromotionTemplateRenderer;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Sends a single personalized promotional campaign email via Brevo with atomic claim and bounce handling.
 */
class SendCampaignDeliveryJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $maxExceptions = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [15, 60, 180];

    public int $timeout = 30;

    public function __construct(public readonly int $deliveryId) {}

    /**
     * Atomically claim the pending delivery, apply optional Redis rate throttling, and send via Brevo.
     */
    public function handle(DailyPromotionTemplateRenderer $renderer, BrevoMailerService $mailer): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        if (config('bookboost.campaigns.rate_limit_throttle_enabled', true)) {
            $limit = max(1, (int) config('bookboost.campaigns.rate_limit_per_second', 20));

            Redis::throttle('brevo-campaign')
                ->block(0)
                ->allow($limit)
                ->every(1)
                ->then(
                    function () use ($renderer, $mailer): void {
                        $this->processDelivery($renderer, $mailer);
                    },
                    function (): void {
                        $this->release(1);
                    }
                );

            return;
        }

        $this->processDelivery($renderer, $mailer);
    }

    private function processDelivery(DailyPromotionTemplateRenderer $renderer, BrevoMailerService $mailer): void
    {
        $claimed = DailyCampaignDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('status', DailyCampaignDelivery::STATUS_PENDING)
            ->update([
                'status' => DailyCampaignDelivery::STATUS_PROCESSING,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $delivery = DailyCampaignDelivery::query()
            ->with(['campaign', 'subscriber'])
            ->find($this->deliveryId);

        if (! $delivery || ! $delivery->campaign || ! $delivery->subscriber) {
            if ($delivery) {
                $this->markPermanentFailure($delivery, 'Campaign delivery record is missing required relations.');
            }

            return;
        }

        if ($this->shouldSkipIneligibleSubscriber($delivery)) {
            $this->markPermanentFailure(
                $delivery,
                'Subscriber is not eligible for delivery ('.$delivery->subscriber->status.').'
            );

            return;
        }

        $personalized = $renderer->personalizeForDelivery(
            $delivery->campaign,
            $delivery,
            $delivery->subscriber,
        );

        $campaignDate = $delivery->campaign->campaign_date?->toDateString()
            ?? now()->toDateString();

        try {
            $messageId = $mailer->sendCampaignEmail(
                toEmail: $delivery->recipient_email,
                subject: $personalized['subject'],
                textContent: $personalized['text'],
                htmlContent: $personalized['html'],
                campaignDate: $campaignDate,
                unsubscribeUrl: $personalized['unsubscribe_url'],
            );

            DB::transaction(function () use ($delivery, $messageId): void {
                $delivery->forceFill([
                    'status' => DailyCampaignDelivery::STATUS_SENT,
                    'sent_at' => now(),
                    'failed_at' => null,
                    'brevo_message_id' => $messageId,
                    'error_message' => null,
                ])->save();

                DailyCampaign::query()
                    ->whereKey($delivery->campaign_id)
                    ->increment('sent_count');
            });
        } catch (BrevoTransientException $exception) {
            $attemptNumber = $this->job ? $this->attempts() : max(1, (int) $delivery->attempts);

            if ($attemptNumber < $this->tries) {
                $delivery->forceFill([
                    'status' => DailyCampaignDelivery::STATUS_PENDING,
                    'error_message' => Str::limit($exception->getMessage(), 490),
                ])->save();

                $this->release($this->backoffForAttempt($attemptNumber));

                return;
            }

            $this->markPermanentFailure($delivery, $exception->getMessage());
            $this->fail($exception);
        } catch (BrevoRecipientBounceException $exception) {
            $now = now();

            DB::transaction(function () use ($delivery, $exception, $now): void {
                $delivery->forceFill([
                    'status' => DailyCampaignDelivery::STATUS_FAILED,
                    'failed_at' => $now,
                    'bounced_at' => $now,
                    'error_message' => Str::limit($exception->getMessage(), 490),
                ])->save();

                NewsletterSubscriber::query()
                    ->whereKey($delivery->subscriber_id)
                    ->update([
                        'status' => NewsletterSubscriber::STATUS_BOUNCED,
                        'bounced_at' => $now,
                        'updated_at' => $now,
                    ]);

                DailyCampaign::query()
                    ->whereKey($delivery->campaign_id)
                    ->update([
                        'failed_count' => DB::raw('failed_count + 1'),
                        'bounced_count' => DB::raw('bounced_count + 1'),
                        'updated_at' => $now,
                    ]);
            });

            $this->fail($exception);
        } catch (BrevoPermanentException|BrevoDeliveryException $exception) {
            $this->markPermanentFailure($delivery, $exception->getMessage());
            $this->fail($exception);
        }
    }

    private function shouldSkipIneligibleSubscriber(DailyCampaignDelivery $delivery): bool
    {
        $status = $delivery->subscriber->status;

        if ($status === NewsletterSubscriber::STATUS_BOUNCED) {
            return true;
        }

        return $delivery->campaign->run_type === DailyCampaign::RUN_TYPE_DAILY
            && $status !== NewsletterSubscriber::STATUS_SUBSCRIBED;
    }

    private function markPermanentFailure(DailyCampaignDelivery $delivery, string $errorMessage): void
    {
        DB::transaction(function () use ($delivery, $errorMessage): void {
            $delivery->forceFill([
                'status' => DailyCampaignDelivery::STATUS_FAILED,
                'failed_at' => now(),
                'error_message' => Str::limit($errorMessage, 490),
            ])->save();

            DailyCampaign::query()
                ->whereKey($delivery->campaign_id)
                ->increment('failed_count');
        });
    }

    private function backoffForAttempt(int $attempt): int
    {
        $index = max(0, $attempt - 1);

        if (isset($this->backoff[$index])) {
            return $this->backoff[$index];
        }

        $last = end($this->backoff);

        return is_int($last) ? $last : 60;
    }
}
