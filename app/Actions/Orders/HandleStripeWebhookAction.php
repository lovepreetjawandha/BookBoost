<?php

namespace App\Actions\Orders;

use App\Models\PromotionOrder;
use App\Services\Contracts\PaymentGatewayInterface;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\SignatureVerificationException;
use UnexpectedValueException;

/**
 * Verifies Stripe webhook signatures and reconciles payment_intent events idempotently.
 */
class HandleStripeWebhookAction
{
    public function __construct(
        private readonly PaymentGatewayInterface $paymentGateway,
        private readonly MarkPromotionOrderPaidAction $markPromotionOrderPaid,
    ) {}

    /**
     * Verify signature, parse webhook event, and update matching PromotionOrder state idempotently.
     *
     * @throws UnexpectedValueException
     * @throws SignatureVerificationException
     */
    public function execute(string $payload, string $sigHeader): void
    {
        $event = $this->paymentGateway->constructWebhookEvent($payload, $sigHeader);

        $eventType = (string) ($event->type ?? '');
        $intentId = (string) ($event->data->object->id ?? '');

        if ($intentId === '') {
            return;
        }

        if ($eventType === 'payment_intent.succeeded') {
            $this->markOrderPaid($intentId);

            return;
        }

        if ($eventType === 'payment_intent.payment_failed') {
            $this->markOrderFailed($intentId);
        }
    }

    private function markOrderPaid(string $intentId): void
    {
        DB::transaction(function () use ($intentId): void {
            $order = PromotionOrder::query()
                ->where('stripe_payment_intent_id', $intentId)
                ->lockForUpdate()
                ->first();

            if (! $order) {
                return;
            }

            $this->markPromotionOrderPaid->execute($order);
        });
    }

    private function markOrderFailed(string $intentId): void
    {
        DB::transaction(function () use ($intentId): void {
            $order = PromotionOrder::query()
                ->where('stripe_payment_intent_id', $intentId)
                ->lockForUpdate()
                ->first();

            if (! $order || $order->status !== PromotionOrder::STATUS_PENDING) {
                return;
            }

            $order->status = PromotionOrder::STATUS_FAILED;
            $order->save();
        });
    }
}
