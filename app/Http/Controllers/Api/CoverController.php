<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams private cover images securely with draft authorization and path traversal guards.
 */
class CoverController extends Controller
{
    /**
     * Stream a book's cover image from private local storage if authorized.
     */
    public function __invoke(Request $request, Book $book): StreamedResponse|JsonResponse
    {
        $user = $request->user('sanctum');
        $isPublished = $book->status === Book::STATUS_PUBLISHED;
        $isOwnerOrAdmin = $user !== null && ($user->isAdmin() || $user->id === $book->user_id);

        if (! $isPublished && ! $isOwnerOrAdmin) {
            return ApiResponse::errorResponse('Cover not found.', 404);
        }

        $path = $book->cover_image;
        if (! is_string($path) || $path === '' || ! $this->isSafeCoverPath($path)) {
            return ApiResponse::errorResponse('Cover not found.', 404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            return ApiResponse::errorResponse('Cover not found.', 404);
        }

        $root = realpath($disk->path(''));
        $fullPath = realpath($disk->path($path));
        if ($root === false || $fullPath === false || ! str_starts_with($fullPath, $root.DIRECTORY_SEPARATOR)) {
            return ApiResponse::errorResponse('Cover not found.', 404);
        }

        $mimeType = $disk->mimeType($path) ?: 'application/octet-stream';

        return $disk->response($path, basename($path), [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $isPublished ? 'public, max-age=3600' : 'private, no-store',
        ], 'inline');
    }

    /**
     * Verify the relative cover path stays inside the covers directory without traversal tokens.
     */
    private function isSafeCoverPath(string $path): bool
    {
        if (
            str_contains($path, '..')
            || str_contains($path, "\0")
            || str_contains($path, '\\')
            || str_starts_with($path, '/')
        ) {
            return false;
        }

        return str_starts_with($path, 'covers/');
    }
}
