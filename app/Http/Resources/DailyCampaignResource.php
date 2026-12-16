<?php

namespace App\Http\Resources;

use App\Models\DailyCampaign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a DailyCampaign model for admin campaign lists and run controls without leaking raw IDs.
 *
 * @mixin DailyCampaign
 */
class DailyCampaignResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $eligible = (int) $this->total_eligible;
        $sent = (int) $this->sent_count;
        $failed = (int) $this->failed_count;
        $opened = (int) $this->opened_count;
        $clicked = (int) $this->clicked_count;
        $proceeded = (int) $this->proceeded_count;
        $unsubscribed = (int) $this->unsubscribed_count;
        $bounced = (int) $this->bounced_count;

        $pending = isset($this->pending_deliveries_count)
            ? (int) $this->pending_deliveries_count
            : max(0, $eligible - $sent - $failed);

        $ignored = isset($this->ignored_deliveries_count)
            ? (int) $this->ignored_deliveries_count
            : max(0, $sent - max($opened, $clicked) - $unsubscribed);

        return [
            'public_token' => $this->public_token,
            'campaign_date' => $this->campaign_date?->toDateString(),
            'run_type' => $this->run_type,
            'status' => $this->status,
            'subject' => $this->subject,
            'batch_id' => $this->batch_id,
            'total_eligible' => $eligible,
            'pending_count' => $pending,
            'sent_count' => $sent,
            'failed_count' => $failed,
            'opened_count' => $opened,
            'clicked_count' => $clicked,
            'proceeded_count' => $proceeded,
            'ignored_count' => $ignored,
            'unsubscribed_count' => $unsubscribed,
            'bounced_count' => $bounced,
            'delivery_rate' => $eligible > 0 ? round(($sent / $eligible) * 100, 2) : 0.0,
            'open_rate' => $sent > 0 ? round(($opened / $sent) * 100, 2) : 0.0,
            'click_rate' => $sent > 0 ? round(($clicked / $sent) * 100, 2) : 0.0,
            'proceed_rate' => $sent > 0 ? round(($proceeded / $sent) * 100, 2) : 0.0,
            'started_at' => $this->started_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'summary_notified_at' => $this->summary_notified_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
