<?php

namespace App\Models;

use App\Models\Concerns\HasPublicToken;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DailyCampaign extends Model
{
    use HasFactory, HasPublicToken;

    public const RUN_TYPE_DAILY = 'daily';

    public const RUN_TYPE_TEST = 'test';

    public const STATUS_PENDING = 'pending';

    public const STATUS_DISPATCHING = 'dispatching';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_COMPLETED_WITH_FAILURES = 'completed_with_failures';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'campaign_date',
        'run_type',
        'unique_daily_key',
        'status',
        'subject',
        'rendered_html',
        'rendered_text',
        'batch_id',
        'total_eligible',
        'sent_count',
        'failed_count',
        'opened_count',
        'clicked_count',
        'proceeded_count',
        'unsubscribed_count',
        'bounced_count',
        'started_at',
        'completed_at',
        'summary_notified_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'campaign_date' => 'date',
            'total_eligible' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'opened_count' => 'integer',
            'clicked_count' => 'integer',
            'proceeded_count' => 'integer',
            'unsubscribed_count' => 'integer',
            'bounced_count' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'summary_notified_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<DailyCampaignDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(DailyCampaignDelivery::class, 'campaign_id');
    }
}
