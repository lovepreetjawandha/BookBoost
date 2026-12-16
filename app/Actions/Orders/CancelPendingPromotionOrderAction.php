<?php

namespace App\Actions\Orders;

use App\Models\PromotionOrder;
use App\Services\Contracts\PaymentGatewayInterface;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Cancels an unpaid pending promotion order after checking Stripe for a completed payment race.
 */
class CancelPendingPromotionOrderAction
{
    public function __construct(
        private readonly PaymentGatewayInterface $paymentGateway,
        private readonly MarkPromotionOrderPaidAction $markPromotionOrderPaid,
    ) {}

    /**
     * Cancel an unpaid pending order, or promote to paid and abort 409 if payment already succeeded.
     */
    public function execute(PromotionOrder $order): PromotionOrder
    {
        $result = DB::transaction(function () use ($order): array {
            $lockedOrder = PromotionOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->status === PromotionOrder::STATUS_PAID) {
                return [
                    'order' => $lockedOrder,
                    'conflict' => 'Paid promotion orders cannot be cancelled.',
                ];
            }

            if ($lockedOrder->status === PromotionOrder::STATUS_FAILED) {
                return [
                    'order' => $lockedOrder,
                    'conflict' => null,
                ];
            }

            if ($lockedOrder->stripe_payment_intent_id) {
                $intentStatus = $this->paymentGateway->retrievePaymentIntentStatus(
                    $lockedOrder->stripe_payment_intent_id
                );

                if ($intentStatus === 'succeeded') {
                    $this->markPromotionOrderPaid->execute($lockedOrder);

                    return [
                        'order' => $lockedOrder,
                        'conflict' => 'Payment already succeeded; your promotion is confirmed.',
                    ];
                }

                $this->paymentGateway->cancelPaymentIntent($lockedOrder->stripe_payment_intent_id);
            }

            $lockedOrder->status = PromotionOrder::STATUS_FAILED;
            $lockedOrder->save();

            return [
                'order' => $lockedOrder,
                'conflict' => null,
            ];
        });

        if ($result['conflict'] !== null) {
            throw new HttpException(409, $result['conflict']);
        }

        return $result['order'];
    }
}
