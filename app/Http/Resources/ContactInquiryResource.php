<?php

namespace App\Http\Resources;

use App\Models\ContactInquiry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a ContactInquiry model for the admin inbox and reply workflows.
 *
 * @mixin ContactInquiry
 */
class ContactInquiryResource extends JsonResource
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
            'public_token' => $this->public_token,
            'name' => $this->name,
            'email' => $this->email,
            'message' => $this->message,
            'status' => $this->status,
            'reply_message' => $this->reply_message,
            'replied_at' => $this->replied_at?->toISOString(),
            'replied_by' => $this->replied_by,
            'replied_by_admin' => $this->whenLoaded('repliedBy', fn (): ?array => $this->repliedBy ? [
                'id' => $this->repliedBy->id,
                'name' => $this->repliedBy->name,
                'email' => $this->repliedBy->email,
            ] : null),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
