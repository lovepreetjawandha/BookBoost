<?php

namespace App\Actions\Orders;

use App\Models\PromotionOrder;
use App\Services\Contracts\PaymentGatewayInterface;
use App\Services\PublicCatalogCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Verifies a pending promotion order against the payment gateway and idempotently marks it paid.
 */
class ConfirmPromotionOrderAction
{
    public function __construct(private readonly PaymentGatewayInterface $paymentGateway) {}

    /**
     * Confirm order payment status with the gateway before locking and marking the order paid.
     */
    public function execute(PromotionOrder $order): PromotionOrder
    {
        if ($order->status === PromotionOrder::STATUS_PAID) {
            return $order;
        }

        if (! $order->stripe_payment_intent_id) {
            throw ValidationException::withMessages([
                'payment' => ['Order does not have an associated payment intent.'],
            ]);
        }

        $intentStatus = $this->paymentGateway->retrievePaymentIntentStatus(
            $order->stripe_payment_intent_id
        );

        if ($intentStatus !== 'succeeded') {
            throw ValidationException::withMessages([
                'payment' => ["Payment has not succeeded yet (status: {$intentStatus})."],
            ]);
        }

        return DB::transaction(function () use ($order): PromotionOrder {
            $lockedOrder = PromotionOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->status === PromotionOrder::STATUS_PAID) {
                return $lockedOrder;
            }

            $lockedOrder->status = PromotionOrder::STATUS_PAID;
            $lockedOrder->paid_at ??= now();
            $lockedOrder->save();

            PublicCatalogCache::forgetCatalog();

            return $lockedOrder;
        });
    }
}
