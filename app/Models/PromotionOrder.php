<?php

namespace App\Models;

use App\Models\Concerns\HasPublicToken;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromotionOrder extends Model
{
    use HasFactory, HasPublicToken;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'book_id',
        'plan_id',
        'promotion_date',
        'promotion_ends_at',
        'amount',
        'status',
        'stripe_payment_intent_id',
        'paid_at',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'promotion_date' => 'date',
            'promotion_ends_at' => 'date',
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Book, $this>
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /**
     * @return BelongsTo<PromotionPlan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PromotionPlan::class, 'plan_id');
    }

    /**
     * Match paid promotion orders active on $date (inclusive start, exclusive end).
     *
     * @param  Builder<PromotionOrder>  $q
     * @return Builder<PromotionOrder>
     */
    public function scopeActiveOn(Builder $q, CarbonInterface $date): Builder
    {
        $dateString = $date->toDateString();

        return $q->where('status', self::STATUS_PAID)
            ->where('promotion_date', '<=', $dateString)
            ->where('promotion_ends_at', '>', $dateString);
    }

    /**
     * Match pending promotion orders that have not expired yet.
     *
     * @param  Builder<PromotionOrder>  $q
     * @return Builder<PromotionOrder>
     */
    public function scopePendingActive(Builder $q): Builder
    {
        return $q->where('status', self::STATUS_PENDING)
            ->where(function (Builder $subQuery): void {
                $subQuery->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }
}
