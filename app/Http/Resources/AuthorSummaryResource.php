<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms an author User model with aggregated book counts for the admin dashboard.
 *
 * @mixin User
 */
class AuthorSummaryResource extends JsonResource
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
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'books_count' => (int) ($this->books_count ?? 0),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
