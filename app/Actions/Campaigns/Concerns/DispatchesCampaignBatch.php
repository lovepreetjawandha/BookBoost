<?php

namespace App\Actions\Campaigns\Concerns;

use App\Jobs\FinalizeDailyCampaignJob;
use App\Jobs\SendCampaignDeliveryJob;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use Illuminate\Bus\Batch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Bus;

/**
 * Shared batch dispatch helper for queueing pending campaign deliveries on the campaigns Redis queue.
 */
trait DispatchesCampaignBatch
{
    /**
     * Stream pending delivery IDs in chunks and dispatch a fault-tolerant Bus::batch with finalization callback.
     */
    protected function dispatchPendingDeliveriesBatch(DailyCampaign $campaign, bool $sync = false): ?string
    {
        $chunkSize = max(1, (int) config('bookboost.campaigns.chunk_size', 250));
        $jobs = [];

        DailyCampaignDelivery::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', DailyCampaignDelivery::STATUS_PENDING)
            ->select(['id'])
            ->chunkById($chunkSize, function (Collection $deliveries) use (&$jobs): void {
                foreach ($deliveries as $delivery) {
                    $jobs[] = new SendCampaignDeliveryJob((int) $delivery->id);
                }
            });

        if ($jobs === []) {
            return null;
        }

        $campaignId = (int) $campaign->id;
        $queue = (string) config('bookboost.campaigns.queue', 'campaigns');
        $connection = $sync ? 'sync' : 'redis';

        $batch = Bus::batch($jobs)
            ->name("Daily Campaign {$campaign->public_token}")
            ->onConnection($connection)
            ->onQueue($queue)
            ->allowFailures()
            ->finally(static function (Batch $batch) use ($campaignId): void {
                FinalizeDailyCampaignJob::dispatch($campaignId);
            })
            ->dispatch();

        return $batch->id;
    }
}
