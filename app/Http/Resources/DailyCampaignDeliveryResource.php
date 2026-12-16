<?php

namespace App\Http\Resources;

use App\Models\DailyCampaignDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a DailyCampaignDelivery record for admin drill-down tables without leaking raw IDs.
 *
 * @mixin DailyCampaignDelivery
 */
class DailyCampaignDeliveryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'public_token' => $this->public_token,
            'recipient_email' => $this->recipient_email,
            'subscriber_status' => $this->whenLoaded('subscriber', fn (): ?string => $this->subscriber?->status),
            'status' => $this->status,
            'brevo_message_id' => $this->brevo_message_id,
            'attempts' => $this->attempts,
            'sent_at' => $this->sent_at?->toISOString(),
            'failed_at' => $this->failed_at?->toISOString(),
            'error_message' => $this->error_message,
            'opened_at' => $this->opened_at?->toISOString(),
            'open_count' => $this->open_count,
            'clicked_at' => $this->clicked_at?->toISOString(),
            'click_count' => $this->click_count,
            'proceeded_at' => $this->proceeded_at?->toISOString(),
            'unsubscribed_at' => $this->unsubscribed_at?->toISOString(),
            'bounced_at' => $this->bounced_at?->toISOString(),
            'is_ignored' => $this->status === DailyCampaignDelivery::STATUS_SENT
                && $this->opened_at === null
                && $this->clicked_at === null
                && $this->unsubscribed_at === null,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
