<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Verifies that an uploaded cover file is a genuine JPEG, PNG, or WebP image via getimagesize and MIME inspection.
 */
class ValidCoverImage implements ValidationRule
{
    private const ALLOWED_IMAGE_TYPES = [
        IMAGETYPE_JPEG,
        IMAGETYPE_PNG,
        IMAGETYPE_WEBP,
    ];

    private const ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * Run the validation rule.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail('The :attribute must be a valid uploaded image file.');

            return;
        }

        $realPath = $value->getRealPath();
        if ($realPath === false || ! is_file($realPath)) {
            $fail('The :attribute could not be read for image verification.');

            return;
        }

        $mime = $value->getMimeType();
        if (! is_string($mime) || ! in_array($mime, self::ALLOWED_MIMES, true)) {
            $fail('The :attribute must be a valid JPEG, PNG, or WebP image.');

            return;
        }

        $imageInfo = @getimagesize($realPath);
        if (
            $imageInfo === false
            || ($imageInfo[0] ?? 0) < 1
            || ($imageInfo[1] ?? 0) < 1
            || ! in_array($imageInfo[2] ?? 0, self::ALLOWED_IMAGE_TYPES, true)
            || ! in_array($imageInfo['mime'] ?? '', self::ALLOWED_MIMES, true)
        ) {
            $fail('The :attribute failed image integrity verification.');
        }
    }
}
