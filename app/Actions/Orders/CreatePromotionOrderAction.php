<?php

namespace App\Actions\Orders;

use App\Models\Book;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\Contracts\PaymentGatewayInterface;
use App\Services\PromotionEligibilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a pending promotion order with server-derived pricing and initializes a PaymentIntent.
 */
class CreatePromotionOrderAction
{
    public function __construct(
        private readonly PaymentGatewayInterface $paymentGateway,
        private readonly PromotionEligibilityService $eligibilityService,
        private readonly MarkPromotionOrderPaidAction $markPromotionOrderPaid,
    ) {}

    /**
     * Validate ownership, eligibility, and scheduling rules, reconcile prior pending orders, and create checkout.
     *
     * @return array{order: PromotionOrder, client_secret: string, publishable_key: string}
     */
    public function execute(User $user, Book $book, PromotionPlan $plan, string $promotionDate): array
    {
        if ($book->user_id !== $user->id) {
            abort(403, 'You do not own this book.');
        }

        $startDate = CarbonImmutable::createFromFormat('!Y-m-d', $promotionDate);
        if ($startDate === false || $startDate->format('Y-m-d') !== $promotionDate) {
            throw ValidationException::withMessages([
                'promotion_date' => ['The promotion date must be a valid YYYY-MM-DD date.'],
            ]);
        }
        $startDate = $startDate->startOfDay();

        $promotionEndsAt = $startDate->addDays($plan->duration_days)->toDateString();
        $serverAmount = number_format((float) $plan->price, 2, '.', '');
        $amountCents = (int) round(((float) $plan->price) * 100);
        $ttlMinutes = max(1, (int) config('bookboost.promotions.pending_checkout_ttl_minutes', 30));

        $result = DB::transaction(function () use (
            $user,
            $book,
            $plan,
            $startDate,
            $promotionEndsAt,
            $serverAmount,
            $amountCents,
            $ttlMinutes,
        ): array {
            $lockedBook = Book::query()
                ->whereKey($book->id)
                ->lockForUpdate()
                ->firstOrFail();

            $pendingOrders = PromotionOrder::query()
                ->where('book_id', $lockedBook->id)
                ->where('status', PromotionOrder::STATUS_PENDING)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $unpaidPendingOrders = [];
            foreach ($pendingOrders as $pendingOrder) {
                if ($pendingOrder->stripe_payment_intent_id) {
                    $intentStatus = $this->paymentGateway->retrievePaymentIntentStatus(
                        $pendingOrder->stripe_payment_intent_id
                    );

                    if ($intentStatus === 'succeeded') {
                        $this->markPromotionOrderPaid->execute($pendingOrder);

                        continue;
                    }
                }

                $unpaidPendingOrders[] = $pendingOrder;
            }

            try {
                if ($lockedBook->status !== Book::STATUS_PUBLISHED) {
                    throw ValidationException::withMessages([
                        'book_token' => ['Only published books can be promoted.'],
                    ]);
                }

                $this->eligibilityService->assertEligibleForCheckout($lockedBook, $plan, $startDate);
            } catch (ValidationException $e) {
                return [
                    'validation_exception' => $e,
                ];
            }

            foreach ($unpaidPendingOrders as $unpaidPendingOrder) {
                if ($unpaidPendingOrder->stripe_payment_intent_id) {
                    $this->paymentGateway->cancelPaymentIntent($unpaidPendingOrder->stripe_payment_intent_id);
                }

                $unpaidPendingOrder->status = PromotionOrder::STATUS_FAILED;
                $unpaidPendingOrder->save();
            }

            $order = PromotionOrder::create([
                'user_id' => $user->id,
                'book_id' => $lockedBook->id,
                'plan_id' => $plan->id,
                'promotion_date' => $startDate->toDateString(),
                'promotion_ends_at' => $promotionEndsAt,
                'amount' => $serverAmount,
                'status' => PromotionOrder::STATUS_PENDING,
                'expires_at' => now()->addMinutes($ttlMinutes),
            ]);

            $intent = $this->paymentGateway->createPaymentIntent(
                $amountCents,
                'usd',
                [
                    'order_id' => (string) $order->id,
                    'user_id' => (string) $user->id,
                    'book_id' => (string) $lockedBook->id,
                    'plan_id' => (string) $plan->id,
                ]
            );

            $order->stripe_payment_intent_id = $intent['id'];
            $order->save();

            return [
                'order' => $order,
                'client_secret' => $intent['client_secret'],
                'publishable_key' => (string) config('services.stripe.key'),
            ];
        });

        if (isset($result['validation_exception'])) {
            throw $result['validation_exception'];
        }

        return $result;
    }
}
