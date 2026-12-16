<?php

namespace App\Models;

use App\Models\Concerns\HasPublicToken;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Book extends Model
{
    use HasFactory, HasPublicToken;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'genre_id',
        'title',
        'description',
        'cover_image',
        'price',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Genre, $this>
     */
    public function genre(): BelongsTo
    {
        return $this->belongsTo(Genre::class);
    }

    /**
     * @return HasMany<PromotionOrder, $this>
     */
    public function promotionOrders(): HasMany
    {
        return $this->hasMany(PromotionOrder::class);
    }

    /**
     * Resolve the single currently active paid promotion order for this book.
     *
     * @return HasOne<PromotionOrder, $this>
     */
    public function activePromotionOrder(): HasOne
    {
        $today = CarbonImmutable::today()->toDateString();

        return $this->hasOne(PromotionOrder::class)
            ->ofMany(
                ['paid_at' => 'max', 'id' => 'max'],
                function (Builder $query) use ($today): void {
                    $query->where('status', PromotionOrder::STATUS_PAID)
                        ->where('promotion_date', '<=', $today)
                        ->where('promotion_ends_at', '>', $today);
                }
            );
    }

    /**
     * Resolve the earliest upcoming paid promotion order scheduled after today.
     *
     * @return HasOne<PromotionOrder, $this>
     */
    public function upcomingPromotionOrder(): HasOne
    {
        $today = CarbonImmutable::today()->toDateString();

        return $this->hasOne(PromotionOrder::class)
            ->ofMany(
                ['promotion_date' => 'min', 'id' => 'min'],
                function (Builder $query) use ($today): void {
                    $query->where('status', PromotionOrder::STATUS_PAID)
                        ->where('promotion_date', '>', $today);
                }
            );
    }

    /**
     * Filter to published books visible in the public catalog.
     *
     * @param  Builder<Book>  $q
     * @return Builder<Book>
     */
    public function scopePublished(Builder $q): Builder
    {
        return $q->where('status', self::STATUS_PUBLISHED);
    }

    /**
     * Filter to books with an active paid promotion on the given date.
     *
     * @param  Builder<Book>  $q
     * @return Builder<Book>
     */
    public function scopeWithActivePromotion(Builder $q, CarbonInterface $date): Builder
    {
        return $q->whereHas('promotionOrders', function (Builder $subQuery) use ($date): void {
            $subQuery->activeOn($date);
        });
    }
}
