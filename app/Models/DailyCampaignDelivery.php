<?php

namespace App\Models;

use App\Models\Concerns\HasPublicToken;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyCampaignDelivery extends Model
{
    use HasFactory, HasPublicToken;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'campaign_id',
        'subscriber_id',
        'recipient_email',
        'status',
        'brevo_message_id',
        'attempts',
        'sent_at',
        'failed_at',
        'error_message',
        'opened_at',
        'open_count',
        'clicked_at',
        'click_count',
        'proceeded_at',
        'unsubscribed_at',
        'bounced_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'open_count' => 'integer',
            'click_count' => 'integer',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
            'opened_at' => 'datetime',
            'clicked_at' => 'datetime',
            'proceeded_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
            'bounced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<DailyCampaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(DailyCampaign::class, 'campaign_id');
    }

    /**
     * @return BelongsTo<NewsletterSubscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(NewsletterSubscriber::class, 'subscriber_id');
    }
}
