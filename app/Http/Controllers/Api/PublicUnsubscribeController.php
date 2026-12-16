<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\NewsletterSubscriber;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Handles public one-click newsletter unsubscribe lookups and idempotent opt-out confirmations.
 */
class PublicUnsubscribeController extends Controller
{
    private const TOKEN_PATTERN = '/^[A-Za-z0-9]{24}\z/';

    /**
     * Return masked subscriber email and current subscription status for an unsubscribe token.
     */
    public function show(string $token): JsonResponse
    {
        $subscriber = $this->findSubscriber($token);

        if (! $subscriber) {
            return ApiResponse::errorResponse('Unsubscribe link not found.', 404);
        }

        return ApiResponse::successResponse([
            'masked_email' => $this->maskEmail((string) $subscriber->email),
            'status' => $subscriber->status,
            'unsubscribed_at' => $subscriber->unsubscribed_at?->toISOString(),
        ]);
    }

    /**
     * Unsubscribe the subscriber idempotently and attribute the opt-out to the matching delivery if supplied.
     */
    public function store(Request $request, string $token): JsonResponse
    {
        $subscriber = $this->findSubscriber($token);

        if (! $subscriber) {
            return ApiResponse::errorResponse('Unsubscribe link not found.', 404);
        }

        $rawDeliveryToken = $request->input('delivery_token') ?? $request->query('delivery');
        $deliveryToken = is_string($rawDeliveryToken) && preg_match(self::TOKEN_PATTERN, trim($rawDeliveryToken)) === 1
            ? trim($rawDeliveryToken)
            : null;

        $freshSubscriber = DB::transaction(function () use ($subscriber, $deliveryToken): NewsletterSubscriber {
            $locked = NewsletterSubscriber::query()
                ->whereKey($subscriber->id)
                ->lockForUpdate()
                ->firstOrFail();

            $now = now();

            if ($locked->status === NewsletterSubscriber::STATUS_SUBSCRIBED) {
                $locked->status = NewsletterSubscriber::STATUS_UNSUBSCRIBED;
                $locked->unsubscribed_at = $locked->unsubscribed_at ?? $now;
                $locked->save();
            }

            if ($deliveryToken !== null) {
                $delivery = DailyCampaignDelivery::query()
                    ->where('public_token', $deliveryToken)
                    ->where('subscriber_id', $locked->id)
                    ->first(['id', 'campaign_id']);

                if ($delivery) {
                    $updatedDelivery = DailyCampaignDelivery::query()
                        ->whereKey($delivery->id)
                        ->whereNull('unsubscribed_at')
                        ->update([
                            'unsubscribed_at' => $now,
                            'updated_at' => $now,
                        ]);

                    if ($updatedDelivery > 0) {
                        DailyCampaign::query()
                            ->whereKey($delivery->campaign_id)
                            ->increment('unsubscribed_count');
                    }
                }
            }

            return $locked;
        });

        return ApiResponse::successResponse([
            'masked_email' => $this->maskEmail((string) $freshSubscriber->email),
            'status' => $freshSubscriber->status,
            'unsubscribed_at' => $freshSubscriber->unsubscribed_at?->toISOString(),
            'message' => 'You have been unsubscribed from BookBoost promotional emails.',
        ]);
    }

    private function findSubscriber(string $token): ?NewsletterSubscriber
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        return NewsletterSubscriber::query()
            ->where('unsubscribe_token', $token)
            ->first();
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        $local = $parts[0] ?? '';
        $domain = $parts[1] ?? '';

        if ($local === '' || $domain === '') {
            return '***';
        }

        return mb_substr($local, 0, 1).'***@'.$domain;
    }
}
