<?php

namespace App\Http\Resources;

use App\Models\Book;
use App\Services\PromotionEligibilityService;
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

        $genre = $this->relationLoaded('genre')
            ? $this->genre
            : ($this->genre_id !== null ? $this->genre()->select(['id', 'name', 'slug'])->first() : null);

        $includeAuthorPromotionContext = $this->resource->relationLoaded('promotionOrders')
            || ($request->is('api/author/*') && $request->user()?->id === $this->user_id);

        $activePlan = $activePromotion?->plan;
        $eligibilityService = $includeAuthorPromotionContext
            ? app(PromotionEligibilityService::class)
            : null;

        return [
            'id' => $this->id,
            'public_token' => $this->public_token,
            'genre_id' => $this->genre_id,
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
            'upcoming_promotion_plan' => $this->when(
                $includeAuthorPromotionContext,
                fn (): ?array => $eligibilityService?->getUpcomingPromotionSummary($this->resource)
            ),
            'promotion_cooldown' => $this->when(
                $includeAuthorPromotionContext,
                fn (): ?array => $eligibilityService?->getBookPromotionBlock($this->resource)
            ),
            'author' => $author ? [
                'id' => $author->id,
                'name' => $author->name,
            ] : null,
            'genre' => $genre ? [
                'id' => $genre->id,
                'name' => $genre->name,
                'slug' => $genre->slug,
            ] : null,
            'promotion_lock' => $this->when(
                $includeAuthorPromotionContext,
                fn (): ?array => $eligibilityService?->getBookEditLock($this->resource)
            ),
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
