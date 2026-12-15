<?php

namespace App\Http\Resources;

use App\Models\PromotionOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a PromotionOrder model into its API representation.
 *
 * @mixin PromotionOrder
 */
class PromotionOrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'public_token' => $this->public_token,
            'book_id' => $this->book_id,
            'plan_id' => $this->plan_id,
            'promotion_date' => $this->promotion_date?->toDateString(),
            'promotion_ends_at' => $this->promotion_ends_at?->toDateString(),
            'amount' => number_format((float) $this->amount, 2, '.', ''),
            'status' => $this->status,
            'stripe_payment_intent_id' => $this->stripe_payment_intent_id,
            'paid_at' => $this->paid_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'book' => $this->whenLoaded('book', fn (): ?array => $this->book ? [
                'id' => $this->book->id,
                'public_token' => $this->book->public_token,
                'title' => $this->book->title,
                'status' => $this->book->status ?? null,
                'cover_url' => $this->book->cover_image ? '/api/public/covers/'.$this->book->public_token : null,
                'cover_version' => BookResource::coverVersion($this->book->cover_image),
            ] : null),
            'plan' => $this->whenLoaded('plan', fn (): ?array => $this->plan ? [
                'id' => $this->plan->id,
                'name' => $this->plan->name,
                'slug' => $this->plan->slug ?? null,
                'price' => isset($this->plan->price) ? number_format((float) $this->plan->price, 2, '.', '') : null,
                'duration_days' => $this->plan->duration_days ?? null,
            ] : null),
            'user' => $this->whenLoaded('user', fn (): ?array => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ] : null),
        ];
    }
}
