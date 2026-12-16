<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PromotionPlan extends Model
{
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'price',
        'description',
        'duration_days',
        'active',
        'all_genres',
        'requires_free_book',
        'allowed_weekdays',
        'cooldown_days',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'duration_days' => 'integer',
            'active' => 'boolean',
            'all_genres' => 'boolean',
            'requires_free_book' => 'boolean',
            'allowed_weekdays' => 'array',
            'cooldown_days' => 'integer',
        ];
    }

    /**
     * @return BelongsToMany<Genre, $this>
     */
    public function genres(): BelongsToMany
    {
        return $this->belongsToMany(Genre::class, 'promotion_plan_genre');
    }

    /**
     * @return HasMany<PromotionOrder, $this>
     */
    public function promotionOrders(): HasMany
    {
        return $this->hasMany(PromotionOrder::class, 'plan_id');
    }

    /**
     * @param  Builder<PromotionPlan>  $q
     * @return Builder<PromotionPlan>
     */
    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }
}
