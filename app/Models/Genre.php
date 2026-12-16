<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Genre extends Model
{
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Book, $this>
     */
    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }

    /**
     * @return BelongsToMany<PromotionPlan, $this>
     */
    public function promotionPlans(): BelongsToMany
    {
        return $this->belongsToMany(PromotionPlan::class, 'promotion_plan_genre');
    }

    /**
     * @param  Builder<Genre>  $q
     * @return Builder<Genre>
     */
    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }
}
