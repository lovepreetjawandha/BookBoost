<?php

namespace App\Http\Resources;

use App\Models\PromotionPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a PromotionPlan model into its API representation.
 *
 * @mixin PromotionPlan
 */
class PromotionPlanResource extends JsonResource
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
            'name' => $this->name,
            'slug' => $this->slug,
            'price' => number_format((float) $this->price, 2, '.', ''),
            'description' => $this->description,
            'duration_days' => $this->duration_days,
            'active' => (bool) $this->active,
            'all_genres' => (bool) $this->all_genres,
            'requires_free_book' => (bool) $this->requires_free_book,
            'allowed_weekdays' => $this->allowed_weekdays !== null
                ? array_values(array_map('intval', $this->allowed_weekdays))
                : null,
            'cooldown_days' => (int) ($this->cooldown_days ?? 30),
            'allowed_genres' => $this->whenLoaded('genres', fn (): array => $this->genres
                ->map(fn ($genre): array => [
                    'id' => $genre->id,
                    'name' => $genre->name,
                    'slug' => $genre->slug,
                ])
                ->values()
                ->all()),
        ];
    }
}
