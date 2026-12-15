<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RuntimeException;

trait HasPublicToken
{
    /**
     * Automatically assign a unique opaque public token before inserting a new record.
     */
    protected static function bootHasPublicToken(): void
    {
        static::creating(function (Model $model): void {
            $existing = $model->getAttribute('public_token');

            if (! is_string($existing) || $existing === '') {
                $model->setAttribute('public_token', static::generateUniquePublicToken());
            }
        });
    }

    /**
     * Bind implicit route model resolution to the opaque public_token column.
     */
    public function getRouteKeyName(): string
    {
        return 'public_token';
    }

    /**
     * Generate a collision-checked 24-character alphanumeric public token.
     */
    public static function generateUniquePublicToken(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $token = Str::random(24);

            if (! static::query()->where('public_token', $token)->exists()) {
                return $token;
            }
        }

        throw new RuntimeException(sprintf('Unable to generate a unique public_token for %s.', static::class));
    }
}
