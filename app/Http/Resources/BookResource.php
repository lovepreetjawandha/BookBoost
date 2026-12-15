<?php

namespace App\Http\Resources;

use App\Models\Book;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a Book model into the public/dashboard API representation.
 *
 * @mixin Book
 */
class BookResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $activePromotion = $this->relationLoaded('activePromotionOrder')
            ? $this->activePromotionOrder
            : $this->activePromotionOrder()->with('plan:id,name,duration_days')->first();

        $author = $this->relationLoaded('author')
            ? $this->author
            : $this->author()->select(['id', 'name'])->first();

        $activePlan = $activePromotion?->plan;

        return [
            'id' => $this->id,
            'public_token' => $this->public_token,
            'title' => $this->title,
            'description' => $this->description,
            'price' => number_format((float) $this->price, 2, '.', ''),
            'status' => $this->status,
            'cover_url' => $this->cover_image ? '/api/public/covers/'.$this->public_token : null,
            'cover_version' => self::coverVersion($this->cover_image),
            'is_featured' => $activePromotion !== null,
            'active_promotion_plan' => $activePromotion && $activePlan ? [
                'id' => $activePlan->id,
                'name' => $activePlan->name,
                'duration_days' => $activePlan->duration_days,
                'promotion_date' => $activePromotion->promotion_date?->toDateString(),
                'promotion_ends_at' => $activePromotion->promotion_ends_at?->toDateString(),
            ] : null,
            'author' => $author ? [
                'id' => $author->id,
                'name' => $author->name,
            ] : null,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }

    /**
     * Compute a deterministic cache-busting version token from the stored cover path.
     */
    public static function coverVersion(?string $coverImage): ?string
    {
        if (! is_string($coverImage) || $coverImage === '') {
            return null;
        }

        return substr(md5($coverImage), 0, 12);
    }
}
