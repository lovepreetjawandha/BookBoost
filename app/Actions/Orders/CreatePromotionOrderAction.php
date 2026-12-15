<?php

namespace App\Actions\Orders;

use App\Models\Book;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\Contracts\PaymentGatewayInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a pending promotion order with server-derived pricing and initializes a PaymentIntent.
 */
class CreatePromotionOrderAction
{
    public function __construct(private readonly PaymentGatewayInterface $paymentGateway) {}

    /**
     * Validate ownership, published state, and active plan, then persist order and PaymentIntent atomically.
     *
     * @return array{order: PromotionOrder, client_secret: string, publishable_key: string}
     */
    public function execute(User $user, Book $book, PromotionPlan $plan, string $promotionDate): array
    {
        if ($book->user_id !== $user->id) {
            abort(403, 'You do not own this book.');
        }

        if ($book->status !== Book::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'book_token' => ['Only published books can be promoted.'],
            ]);
        }

        if (! $plan->active) {
            throw ValidationException::withMessages([
                'plan_id' => ['The selected promotion plan is not active.'],
            ]);
        }

        $startDate = CarbonImmutable::parse($promotionDate)->startOfDay();
        $promotionEndsAt = $startDate->addDays($plan->duration_days)->toDateString();
        $serverAmount = number_format((float) $plan->price, 2, '.', '');
        $amountCents = (int) round(((float) $plan->price) * 100);

        return DB::transaction(function () use (
            $user,
            $book,
            $plan,
            $startDate,
            $promotionEndsAt,
            $serverAmount,
            $amountCents
        ): array {
            $order = PromotionOrder::create([
                'user_id' => $user->id,
                'book_id' => $book->id,
                'plan_id' => $plan->id,
                'promotion_date' => $startDate->toDateString(),
                'promotion_ends_at' => $promotionEndsAt,
                'amount' => $serverAmount,
                'status' => PromotionOrder::STATUS_PENDING,
            ]);

            $intent = $this->paymentGateway->createPaymentIntent(
                $amountCents,
                'usd',
                [
                    'order_id' => (string) $order->id,
                    'user_id' => (string) $user->id,
                    'book_id' => (string) $book->id,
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
    }
}
