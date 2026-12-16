<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Public\TrackCampaignProceedRequest;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Records public email campaign engagement events (open pixel, CTA click redirect, and SPA proceed beacon).
 */
class PublicCampaignTrackingController extends Controller
{
    /**
     * Base64-encoded 43-byte 1x1 transparent GIF89a image.
     */
    private const TRANSPARENT_GIF_BASE64 = 'R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==';

    private const TOKEN_PATTERN = '/^[A-Za-z0-9]{24}\z/';

    private const SAFE_TARGET_PATTERN = '/^\/(books(\/[A-Za-z0-9]{24})?|contact)\z/';

    /**
     * Record an email open once per delivery and always return a 1x1 transparent GIF without leaking errors.
     */
    public function open(string $deliveryToken): Response
    {
        $normalizedToken = str_ends_with($deliveryToken, '.gif') && strlen($deliveryToken) === 28
            ? substr($deliveryToken, 0, 24)
            : $deliveryToken;

        if (preg_match(self::TOKEN_PATTERN, $normalizedToken) === 1) {
            $delivery = DailyCampaignDelivery::query()
                ->where('public_token', $normalizedToken)
                ->first(['id', 'campaign_id']);

            if ($delivery) {
                DB::transaction(function () use ($delivery): void {
                    $now = now();

                    $firstOpen = DailyCampaignDelivery::query()
                        ->whereKey($delivery->id)
                        ->whereNull('opened_at')
                        ->update([
                            'opened_at' => $now,
                            'open_count' => DB::raw('open_count + 1'),
                            'updated_at' => $now,
                        ]);

                    if ($firstOpen > 0) {
                        DailyCampaign::query()
                            ->whereKey($delivery->campaign_id)
                            ->increment('opened_count');
                    } else {
                        DailyCampaignDelivery::query()
                            ->whereKey($delivery->id)
                            ->increment('open_count');
                    }
                });
            }
        }

        $gifBinary = base64_decode(self::TRANSPARENT_GIF_BASE64, true) ?: '';

        return response($gifBinary, 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Length' => (string) strlen($gifBinary),
        ]);
    }

    /**
     * Record a CTA click, backfill opened_at if needed, and redirect safely to an allowlisted internal path.
     */
    public function click(Request $request, string $deliveryToken): RedirectResponse
    {
        $safeTarget = $this->sanitizeTarget($request->query('target'));

        if (preg_match(self::TOKEN_PATTERN, $deliveryToken) !== 1) {
            return redirect($safeTarget);
        }

        $delivery = DailyCampaignDelivery::query()
            ->where('public_token', $deliveryToken)
            ->first(['id', 'campaign_id', 'public_token']);

        if (! $delivery) {
            return redirect($safeTarget);
        }

        DB::transaction(function () use ($delivery): void {
            $now = now();

            $firstOpen = DailyCampaignDelivery::query()
                ->whereKey($delivery->id)
                ->whereNull('opened_at')
                ->update([
                    'opened_at' => $now,
                    'open_count' => DB::raw('CASE WHEN open_count = 0 THEN 1 ELSE open_count END'),
                    'updated_at' => $now,
                ]);

            $firstClick = DailyCampaignDelivery::query()
                ->whereKey($delivery->id)
                ->whereNull('clicked_at')
                ->update([
                    'clicked_at' => $now,
                    'click_count' => DB::raw('click_count + 1'),
                    'updated_at' => $now,
                ]);

            if ($firstClick === 0) {
                DailyCampaignDelivery::query()
                    ->whereKey($delivery->id)
                    ->increment('click_count');
            }

            if ($firstOpen > 0 || $firstClick > 0) {
                $campaignUpdates = ['updated_at' => $now];

                if ($firstOpen > 0) {
                    $campaignUpdates['opened_count'] = DB::raw('opened_count + 1');
                }

                if ($firstClick > 0) {
                    $campaignUpdates['clicked_count'] = DB::raw('clicked_count + 1');
                }

                DailyCampaign::query()
                    ->whereKey($delivery->campaign_id)
                    ->update($campaignUpdates);
            }
        });

        return redirect($safeTarget.'?bb_dt='.$delivery->public_token);
    }

    /**
     * Record a downstream proceed action from the SPA idempotently.
     */
    public function proceed(TrackCampaignProceedRequest $request): JsonResponse
    {
        $token = $request->validated()['delivery_token'];

        $delivery = DailyCampaignDelivery::query()
            ->where('public_token', $token)
            ->first(['id', 'campaign_id']);

        if (! $delivery) {
            return ApiResponse::errorResponse('Campaign delivery not found.', 404);
        }

        $alreadyRecorded = DB::transaction(function () use ($delivery): bool {
            $now = now();

            $updated = DailyCampaignDelivery::query()
                ->whereKey($delivery->id)
                ->whereNull('proceeded_at')
                ->update([
                    'proceeded_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($updated > 0) {
                DailyCampaign::query()
                    ->whereKey($delivery->campaign_id)
                    ->increment('proceeded_count');

                return false;
            }

            return true;
        });

        return ApiResponse::successResponse([
            'recorded' => true,
            'already_recorded' => $alreadyRecorded,
        ]);
    }

    private function sanitizeTarget(mixed $rawTarget): string
    {
        if (! is_string($rawTarget)) {
            return '/books';
        }

        $candidate = trim($rawTarget);

        if ($candidate === '' || preg_match(self::SAFE_TARGET_PATTERN, $candidate) !== 1) {
            return '/books';
        }

        return $candidate;
    }
}
