<?php

namespace App\Actions\Campaigns;

use App\Actions\Campaigns\Concerns\DispatchesCampaignBatch;
use App\Models\AdminActionLog;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Re-queues failed deliveries of a campaign back onto the campaigns Redis queue and audits the retry.
 */
class RetryFailedCampaignDeliveriesAction
{
    use DispatchesCampaignBatch;

    /**
     * Reset failed deliveries to pending, log the admin action, and dispatch a new batch.
     */
    public function execute(
        DailyCampaign $campaign,
        ?User $admin = null,
        ?string $ipAddress = null,
        bool $sync = false,
    ): int {
        $requeuedCount = DB::transaction(function () use ($campaign, $admin, $ipAddress): int {
            $lockedCampaign = DailyCampaign::query()
                ->whereKey($campaign->id)
                ->lockForUpdate()
                ->firstOrFail();

            $updated = DailyCampaignDelivery::query()
                ->where('campaign_id', $lockedCampaign->id)
                ->where('status', DailyCampaignDelivery::STATUS_FAILED)
                ->update([
                    'status' => DailyCampaignDelivery::STATUS_PENDING,
                    'failed_at' => null,
                    'error_message' => null,
                    'updated_at' => now(),
                ]);

            if ($updated === 0) {
                return 0;
            }

            $lockedCampaign->forceFill([
                'failed_count' => 0,
                'status' => DailyCampaign::STATUS_DISPATCHING,
                'completed_at' => null,
            ])->save();

            if ($admin !== null) {
                AdminActionLog::create([
                    'admin_id' => $admin->id,
                    'action' => 'campaign.retry_failed',
                    'target_type' => DailyCampaign::class,
                    'target_id' => $lockedCampaign->id,
                    'metadata' => [
                        'campaign_token' => $lockedCampaign->public_token,
                        'campaign_date' => $lockedCampaign->campaign_date?->toDateString(),
                        'requeued_count' => $updated,
                    ],
                    'ip_address' => $ipAddress,
                ]);
            }

            return $updated;
        });

        if ($requeuedCount === 0) {
            return 0;
        }

        $freshCampaign = $campaign->fresh() ?? $campaign;
        $batchId = $this->dispatchPendingDeliveriesBatch($freshCampaign, $sync);

        if ($batchId !== null) {
            $freshCampaign->forceFill([
                'batch_id' => $batchId,
            ])->save();
        }

        return $requeuedCount;
    }
}
