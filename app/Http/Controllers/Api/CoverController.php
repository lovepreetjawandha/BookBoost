<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams private cover images securely with draft authorization, conditional caching, and web-server offloading.
 */
class CoverController extends Controller
{
    /**
     * Stream or offload a book's cover image from private local storage if authorized.
     */
    public function __invoke(Request $request, Book $book): Response|StreamedResponse|JsonResponse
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

        $publicMaxAge = max(0, (int) config('bookboost.covers.public_max_age', 86400));
        $baseHeaders = [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $isPublished ? "public, max-age={$publicMaxAge}" : 'private, no-store',
        ];

        if ($isPublished) {
            $lastModified = $disk->lastModified($path);
            $size = $disk->size($path);
            $etag = '"'.md5($path.'|'.$lastModified.'|'.$size).'"';

            $baseHeaders['ETag'] = $etag;
            $baseHeaders['Last-Modified'] = gmdate('D, d M Y H:i:s', $lastModified).' GMT';

            if ($this->isNotModified($request, $etag, $lastModified)) {
                return response('', 304, $baseHeaders);
            }
        }

        $mimeType = $disk->mimeType($path) ?: 'application/octet-stream';
        $responseHeaders = array_merge($baseHeaders, [
            'Content-Type' => $mimeType,
        ]);

        $driver = (string) config('bookboost.covers.driver', 'php');

        if ($driver === 'x-accel') {
            $prefix = (string) config('bookboost.covers.x_accel_prefix', '/_internal_covers');
            $relativeCoverPath = ltrim(substr($path, strlen('covers/')), '/');
            $responseHeaders['X-Accel-Redirect'] = rtrim($prefix, '/').'/'.$relativeCoverPath;

            return response('', 200, $responseHeaders);
        }

        if ($driver === 'x-sendfile') {
            $responseHeaders['X-Sendfile'] = $fullPath;

            return response('', 200, $responseHeaders);
        }

        return $disk->response($path, basename($path), $responseHeaders, 'inline');
    }

    /**
     * Evaluate conditional request headers (If-None-Match / If-Modified-Since) for published covers.
     */
    private function isNotModified(Request $request, string $etag, int $lastModified): bool
    {
        $ifNoneMatch = $request->headers->get('If-None-Match');
        if ($ifNoneMatch !== null && trim($ifNoneMatch) !== '') {
            foreach (explode(',', $ifNoneMatch) as $candidate) {
                $tag = trim($candidate);
                if (str_starts_with($tag, 'W/')) {
                    $tag = ltrim(substr($tag, 2));
                }

                if ($tag === '*' || $tag === $etag) {
                    return true;
                }
            }

            return false;
        }

        $ifModifiedSince = $request->headers->get('If-Modified-Since');
        if ($ifModifiedSince !== null && trim($ifModifiedSince) !== '') {
            $modifiedSinceTimestamp = strtotime($ifModifiedSince);
            if ($modifiedSinceTimestamp !== false && $modifiedSinceTimestamp >= $lastModified) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify the relative cover path stays inside the covers directory without traversal or header-injection bytes.
     */
    private function isSafeCoverPath(string $path): bool
    {
        if (
            str_contains($path, '..')
            || str_contains($path, "\0")
            || str_contains($path, "\r")
            || str_contains($path, "\n")
            || str_contains($path, '\\')
            || str_starts_with($path, '/')
        ) {
            return false;
        }

        return str_starts_with($path, 'covers/');
    }
}
