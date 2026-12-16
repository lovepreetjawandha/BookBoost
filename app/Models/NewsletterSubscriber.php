<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use RuntimeException;

class NewsletterSubscriber extends Model
{
    use HasFactory;

    public const STATUS_SUBSCRIBED = 'subscribed';

    public const STATUS_UNSUBSCRIBED = 'unsubscribed';

    public const STATUS_BOUNCED = 'bounced';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'subscribed_at',
    ];

    /**
     * Ensure new subscribers receive a valid status and opaque unsubscribe token.
     */
    protected static function booted(): void
    {
        static::creating(function (NewsletterSubscriber $subscriber): void {
            $status = $subscriber->getAttribute('status');

            if (! is_string($status) || $status === '') {
                $subscriber->setAttribute('status', self::STATUS_SUBSCRIBED);
            }

            $token = $subscriber->getAttribute('unsubscribe_token');

            if (! is_string($token) || $token === '') {
                $subscriber->setAttribute('unsubscribe_token', static::generateUniqueUnsubscribeToken());
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subscribed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
            'bounced_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<DailyCampaignDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(DailyCampaignDelivery::class, 'subscriber_id');
    }

    /**
     * Filter to subscribers eligible to receive promotional email campaigns.
     *
     * @param  Builder<NewsletterSubscriber>  $query
     * @return Builder<NewsletterSubscriber>
     */
    public function scopeSubscribed(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SUBSCRIBED);
    }

    /**
     * Generate a collision-checked 24-character alphanumeric unsubscribe token.
     */
    public static function generateUniqueUnsubscribeToken(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $token = Str::random(24);

            if (! static::query()->where('unsubscribe_token', $token)->exists()) {
                return $token;
            }
        }

        throw new RuntimeException('Unable to generate a unique unsubscribe_token for NewsletterSubscriber.');
    }
}
