<?php

namespace App\Jobs;

use App\Models\AdminNotification;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes authoritative campaign totals, finalizes campaign status, creates one AdminNotification,
 * and dispatches the admin summary email job once per campaign run.
 */
class FinalizeDailyCampaignJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public readonly int $campaignId)
    {
        $this->onQueue((string) config('bookboost.campaigns.queue', 'campaigns'));
    }

    /**
     * Recompute campaign counters under row lock and emit admin summary notifications idempotently.
     */
    public function handle(): void
    {
        DB::transaction(function (): void {
            $campaign = DailyCampaign::query()
                ->whereKey($this->campaignId)
                ->lockForUpdate()
                ->first();

            if (! $campaign) {
                return;
            }

            $aggregates = DailyCampaignDelivery::query()
                ->where('campaign_id', $campaign->id)
                ->selectRaw('COUNT(*) as total_eligible')
                ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as sent_count', [DailyCampaignDelivery::STATUS_SENT])
                ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as failed_count', [DailyCampaignDelivery::STATUS_FAILED])
                ->selectRaw('SUM(CASE WHEN opened_at IS NOT NULL THEN 1 ELSE 0 END) as opened_count')
                ->selectRaw('SUM(CASE WHEN clicked_at IS NOT NULL THEN 1 ELSE 0 END) as clicked_count')
                ->selectRaw('SUM(CASE WHEN proceeded_at IS NOT NULL THEN 1 ELSE 0 END) as proceeded_count')
                ->selectRaw('SUM(CASE WHEN unsubscribed_at IS NOT NULL THEN 1 ELSE 0 END) as unsubscribed_count')
                ->selectRaw('SUM(CASE WHEN bounced_at IS NOT NULL THEN 1 ELSE 0 END) as bounced_count')
                ->first();

            $totalEligible = (int) ($aggregates->total_eligible ?? 0);
            $sentCount = (int) ($aggregates->sent_count ?? 0);
            $failedCount = (int) ($aggregates->failed_count ?? 0);
            $openedCount = (int) ($aggregates->opened_count ?? 0);
            $clickedCount = (int) ($aggregates->clicked_count ?? 0);
            $proceededCount = (int) ($aggregates->proceeded_count ?? 0);
            $unsubscribedCount = (int) ($aggregates->unsubscribed_count ?? 0);
            $bouncedCount = (int) ($aggregates->bounced_count ?? 0);

            $status = $failedCount > 0
                ? DailyCampaign::STATUS_COMPLETED_WITH_FAILURES
                : DailyCampaign::STATUS_COMPLETED;

            $campaign->forceFill([
                'total_eligible' => $totalEligible,
                'sent_count' => $sentCount,
                'failed_count' => $failedCount,
                'opened_count' => $openedCount,
                'clicked_count' => $clickedCount,
                'proceeded_count' => $proceededCount,
                'unsubscribed_count' => $unsubscribedCount,
                'bounced_count' => $bouncedCount,
                'status' => $status,
                'completed_at' => $campaign->completed_at ?? now(),
            ]);

            if ($campaign->summary_notified_at !== null) {
                $campaign->save();

                return;
            }

            $campaign->summary_notified_at = now();
            $campaign->save();

            $dateLabel = $campaign->campaign_date?->toDateString() ?? now()->toDateString();
            $runLabel = $campaign->run_type === DailyCampaign::RUN_TYPE_TEST ? 'Test Campaign' : 'Daily Campaign';

            AdminNotification::create([
                'type' => AdminNotification::TYPE_CAMPAIGN_COMPLETED,
                'title' => "{$runLabel} Summary ({$dateLabel})",
                'message' => sprintf(
                    'Delivered %s of %s emails (%s failed, %s bounced).',
                    number_format($sentCount),
                    number_format($totalEligible),
                    number_format($failedCount),
                    number_format($bouncedCount),
                ),
                'data' => [
                    'campaign_token' => $campaign->public_token,
                    'campaign_date' => $dateLabel,
                    'run_type' => $campaign->run_type,
                    'status' => $status,
                    'total_eligible' => $totalEligible,
                    'sent_count' => $sentCount,
                    'failed_count' => $failedCount,
                    'opened_count' => $openedCount,
                    'clicked_count' => $clickedCount,
                    'proceeded_count' => $proceededCount,
                    'unsubscribed_count' => $unsubscribedCount,
                    'bounced_count' => $bouncedCount,
                ],
            ]);

            SendAdminCampaignSummaryNotificationJob::dispatch($campaign->id)->afterCommit();
        });
    }
}
