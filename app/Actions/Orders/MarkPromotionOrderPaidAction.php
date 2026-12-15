<?php

namespace App\Actions\Orders;

use App\Jobs\SendPromotionConfirmedEmailJob;
use App\Models\PromotionOrder;
use App\Services\PublicCatalogCache;

/**
 * Transitions a row-locked promotion order to paid once, invalidates cache, and queues a receipt after commit.
 */
class MarkPromotionOrderPaidAction
{
    /**
     * Mark the locked order paid if not already paid; caller must hold an active DB transaction and row lock.
     */
    public function execute(PromotionOrder $lockedOrder): PromotionOrder
    {
        if ($lockedOrder->status === PromotionOrder::STATUS_PAID) {
            return $lockedOrder;
        }

        $lockedOrder->status = PromotionOrder::STATUS_PAID;
        $lockedOrder->paid_at ??= now();
        $lockedOrder->save();

        PublicCatalogCache::forgetCatalog();
        SendPromotionConfirmedEmailJob::dispatch($lockedOrder->id)->afterCommit();

        return $lockedOrder;
    }
}
