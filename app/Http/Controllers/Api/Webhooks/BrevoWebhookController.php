<?php

namespace App\Http\Controllers\Api\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\NewsletterSubscriber;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reconciles single or batched Brevo transactional email webhook events against campaign deliveries.
 */
class BrevoWebhookController extends Controller
{
    /**
     * @var list<string>
     */
    private const HARD_FAILURE_EVENTS = [
        'hard_bounce',
        'spam',
        'blocked',
        'invalid_email',
    ];

    /**
     * Verify shared webhook secret and process incoming Brevo delivery/engagement events.
     */
    public function __invoke(Request $request): JsonResponse
    {
        if (! $this->isAuthorized($request)) {
            return ApiResponse::errorResponse('Unauthorized Brevo webhook request.', 401);
        }

        $decoded = json_decode($request->getContent(), true);
        if (! is_array($decoded)) {
            return ApiResponse::errorResponse('Invalid Brevo webhook JSON payload.', 400);
        }

        $events = array_is_list($decoded) ? $decoded : [$decoded];
        $processed = 0;

        foreach ($events as $event) {
            if (! is_array($event)) {
                continue;
            }

            if ($this->reconcileEvent($event)) {
                $processed++;
            }
        }

        return ApiResponse::successResponse([
            'received' => true,
            'processed' => $processed,
        ]);
    }

    private function isAuthorized(Request $request): bool
    {
        $expectedSecret = trim((string) config('services.brevo.webhook_secret'));
        if ($expectedSecret === '') {
            return false;
        }

        $candidates = [
            $request->header('X-BookBoost-Brevo-Token'),
            $request->bearerToken(),
            $request->query('token'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && hash_equals($expectedSecret, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function reconcileEvent(array $event): bool
    {
        $eventType = mb_strtolower(trim((string) ($event['event'] ?? '')));
        if ($eventType === '') {
            return false;
        }

        $rawMessageId = $event['message-id'] ?? $event['messageId'] ?? null;
        if (! is_string($rawMessageId) || trim($rawMessageId) === '') {
            return false;
        }

        $matched = $this->findDeliveryByMessageId($rawMessageId);
        if (! $matched) {
            return false;
        }

        $reason = trim((string) ($event['reason'] ?? $event['error'] ?? ''));

        DB::transaction(function () use ($matched, $eventType, $reason): void {
            $campaign = DailyCampaign::query()
                ->whereKey($matched->campaign_id)
                ->lockForUpdate()
                ->first();

            $delivery = DailyCampaignDelivery::query()
                ->whereKey($matched->id)
                ->lockForUpdate()
                ->first();

            if (! $campaign || ! $delivery) {
                return;
            }

            $now = now();

            if ($eventType === 'delivered') {
                if ($delivery->status !== DailyCampaignDelivery::STATUS_SENT) {
                    if ($delivery->status === DailyCampaignDelivery::STATUS_FAILED) {
                        $campaign->failed_count = max(0, $campaign->failed_count - 1);
                    }
                    $campaign->sent_count++;
                }

                $delivery->status = DailyCampaignDelivery::STATUS_SENT;
                $delivery->sent_at = $delivery->sent_at ?? $now;
                $delivery->failed_at = null;
                $delivery->error_message = null;
                $delivery->save();
                $campaign->save();

                return;
            }

            if (in_array($eventType, ['opened', 'unique_opened', 'first_opening'], true)) {
                if ($delivery->opened_at === null) {
                    $delivery->opened_at = $now;
                    $campaign->opened_count++;
                }

                $delivery->open_count++;
                $delivery->save();
                $campaign->save();

                return;
            }

            if ($eventType === 'click') {
                if ($delivery->opened_at === null) {
                    $delivery->opened_at = $now;
                    $delivery->open_count = max(1, (int) $delivery->open_count);
                    $campaign->opened_count++;
                }

                if ($delivery->clicked_at === null) {
                    $delivery->clicked_at = $now;
                    $campaign->clicked_count++;
                }

                $delivery->click_count++;
                $delivery->save();
                $campaign->save();

                return;
            }

            if (in_array($eventType, self::HARD_FAILURE_EVENTS, true)) {
                if ($delivery->status === DailyCampaignDelivery::STATUS_SENT) {
                    $campaign->sent_count = max(0, $campaign->sent_count - 1);
                }

                if ($delivery->status !== DailyCampaignDelivery::STATUS_FAILED) {
                    $campaign->failed_count++;
                }

                if ($delivery->bounced_at === null) {
                    $campaign->bounced_count++;
                }

                $delivery->status = DailyCampaignDelivery::STATUS_FAILED;
                $delivery->failed_at = $delivery->failed_at ?? $now;
                $delivery->bounced_at = $delivery->bounced_at ?? $now;
                $delivery->error_message = Str::limit(
                    $reason !== '' ? $reason : "Brevo webhook event: {$eventType}",
                    490
                );
                $delivery->save();
                $campaign->save();

                $subscriber = NewsletterSubscriber::query()
                    ->whereKey($delivery->subscriber_id)
                    ->lockForUpdate()
                    ->first();

                if ($subscriber) {
                    $subscriber->status = NewsletterSubscriber::STATUS_BOUNCED;
                    $subscriber->bounced_at = $subscriber->bounced_at ?? $now;
                    $subscriber->save();
                }

                return;
            }

            if (in_array($eventType, ['soft_bounce', 'deferred'], true)) {
                $delivery->error_message = Str::limit(
                    $reason !== '' ? $reason : "Brevo webhook event: {$eventType}",
                    490
                );
                $delivery->save();

                return;
            }

            if ($eventType === 'unsubscribed') {
                if ($delivery->unsubscribed_at === null) {
                    $delivery->unsubscribed_at = $now;
                    $delivery->save();
                    $campaign->unsubscribed_count++;
                    $campaign->save();
                }

                $subscriber = NewsletterSubscriber::query()
                    ->whereKey($delivery->subscriber_id)
                    ->lockForUpdate()
                    ->first();

                if ($subscriber && $subscriber->status === NewsletterSubscriber::STATUS_SUBSCRIBED) {
                    $subscriber->status = NewsletterSubscriber::STATUS_UNSUBSCRIBED;
                    $subscriber->unsubscribed_at = $subscriber->unsubscribed_at ?? $now;
                    $subscriber->save();
                }
            }
        });

        return true;
    }

    private function findDeliveryByMessageId(string $rawMessageId): ?DailyCampaignDelivery
    {
        $trimmed = trim($rawMessageId);
        $bare = trim($trimmed, "<> \t\n\r\0\x0B");

        if ($bare === '') {
            return null;
        }

        $candidates = array_values(array_unique([
            $trimmed,
            $bare,
            "<{$bare}>",
        ]));

        return DailyCampaignDelivery::query()
            ->whereIn('brevo_message_id', $candidates)
            ->first(['id', 'campaign_id']);
    }
}
