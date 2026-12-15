<?php

namespace App\Actions\Books;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Persists and cleans up private book cover images on the local storage disk.
 */
class StoreCoverImageAction
{
    private const MIME_EXTENSION_MAP = [
        'image/jpeg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/x-png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/bmp' => 'bmp',
        'image/x-ms-bmp' => 'bmp',
        'image/x-bmp' => 'bmp',
        'image/avif' => 'avif',
    ];

    /**
     * Store an uploaded cover image with a UUID filename without deleting any prior cover.
     */
    public function storeOnly(UploadedFile $file): string
    {
        $mime = $file->getMimeType();
        $extension = self::MIME_EXTENSION_MAP[$mime ?? ''] ?? $file->guessExtension() ?? 'jpg';
        $filename = Str::uuid()->toString().'.'.$extension;

        $disk = Storage::disk('local');
        $storedPath = $disk->putFileAs('covers', $file, $filename);

        if ($storedPath === false) {
            throw new RuntimeException('Failed to store uploaded cover image.');
        }

        return $storedPath;
    }

    /**
     * Store an uploaded cover image with a UUID filename and delete any replaceable prior cover.
     */
    public function execute(UploadedFile $file, ?string $previousCoverPath = null): string
    {
        $storedPath = $this->storeOnly($file);

        if ($previousCoverPath !== $storedPath) {
            $this->delete($previousCoverPath);
        }

        return $storedPath;
    }

    /**
     * Delete a stored cover file from local disk, preserving seeded assets and ignoring unsafe paths.
     */
    public function delete(?string $coverPath): void
    {
        if (! is_string($coverPath) || $coverPath === '') {
            return;
        }

        if (
            ! str_starts_with($coverPath, 'covers/')
            || str_starts_with($coverPath, 'covers/seed-book-')
            || str_contains($coverPath, '..')
            || str_contains($coverPath, '\\')
            || str_contains($coverPath, "\0")
        ) {
            return;
        }

        $disk = Storage::disk('local');
        if ($disk->exists($coverPath)) {
            $disk->delete($coverPath);
        }
    }
}
