<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreGenreRequest;
use App\Http\Requests\Admin\UpdateGenreRequest;
use App\Http\Resources\GenreResource;
use App\Models\AdminActionLog;
use App\Models\Genre;
use App\Services\PublicCatalogCache;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Exposes admin CRUD endpoints for managing catalog genres with audit logging and cache invalidation.
 */
class AdminGenreController extends Controller
{
    /**
     * List genres sorted alphabetically by name with book counts (paginated when page or per_page is supplied).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Genre::query()
            ->withCount('books')
            ->orderBy('name')
            ->orderBy('id');

        if ($request->has('page') || $request->has('per_page')) {
            $rawPerPage = $request->input('per_page');
            $perPage = is_numeric($rawPerPage) ? max(1, min(50, (int) $rawPerPage)) : 12;
            $page = max(1, (int) $request->input('page', 1));

            $paginator = $query->paginate($perPage, ['*'], 'page', $page);

            return ApiResponse::successResponse(
                GenreResource::collection($paginator->items())->resolve($request),
                [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ]
            );
        }

        $genres = $query->get();

        return ApiResponse::successResponse(
            GenreResource::collection($genres)->resolve($request)
        );
    }

    /**
     * Create a new genre, record an admin audit log, and invalidate the public catalog cache.
     */
    public function store(StoreGenreRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $genre = DB::transaction(function () use ($request, $validated): Genre {
            $genre = Genre::create([
                'name' => $validated['name'],
                'slug' => $validated['slug'],
                'active' => (bool) ($validated['active'] ?? true),
            ]);

            AdminActionLog::create([
                'admin_id' => $request->user()->id,
                'action' => 'genre.created',
                'target_type' => Genre::class,
                'target_id' => $genre->id,
                'metadata' => [
                    'name' => $genre->name,
                    'slug' => $genre->slug,
                    'active' => $genre->active,
                ],
                'ip_address' => $request->ip(),
            ]);

            return $genre;
        });

        PublicCatalogCache::forgetCatalog();

        return ApiResponse::successResponse(GenreResource::make($genre), null, 201);
    }

    /**
     * Update a genre's display name or active state while keeping its slug immutable.
     */
    public function update(UpdateGenreRequest $request, Genre $genre): JsonResponse
    {
        $validated = $request->validated();

        $updatedGenre = DB::transaction(function () use ($request, $genre, $validated): Genre {
            $lockedGenre = Genre::query()
                ->whereKey($genre->id)
                ->lockForUpdate()
                ->firstOrFail();

            $attributes = [];
            if (array_key_exists('name', $validated)) {
                $attributes['name'] = $validated['name'];
            }
            if (array_key_exists('active', $validated)) {
                $attributes['active'] = (bool) $validated['active'];
            }

            if ($attributes !== []) {
                $lockedGenre->update($attributes);
            }

            AdminActionLog::create([
                'admin_id' => $request->user()->id,
                'action' => 'genre.updated',
                'target_type' => Genre::class,
                'target_id' => $lockedGenre->id,
                'metadata' => [
                    'name' => $lockedGenre->name,
                    'slug' => $lockedGenre->slug,
                    'active' => $lockedGenre->active,
                ],
                'ip_address' => $request->ip(),
            ]);

            return $lockedGenre;
        });

        PublicCatalogCache::forgetCatalog();

        return ApiResponse::successResponse(GenreResource::make($updatedGenre));
    }

    /**
     * Delete an unused genre, rejecting genres referenced by books or promotion plans with 409 Conflict.
     */
    public function destroy(Request $request, Genre $genre): JsonResponse
    {
        $deleted = DB::transaction(function () use ($request, $genre): bool {
            $lockedGenre = Genre::query()
                ->whereKey($genre->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedGenre->books()->exists() || $lockedGenre->promotionPlans()->exists()) {
                return false;
            }

            $genreId = $lockedGenre->id;
            $metadata = [
                'name' => $lockedGenre->name,
                'slug' => $lockedGenre->slug,
            ];

            $lockedGenre->delete();

            AdminActionLog::create([
                'admin_id' => $request->user()->id,
                'action' => 'genre.deleted',
                'target_type' => Genre::class,
                'target_id' => $genreId,
                'metadata' => $metadata,
                'ip_address' => $request->ip(),
            ]);

            return true;
        });

        if (! $deleted) {
            return ApiResponse::errorResponse(
                'Cannot delete a genre that is referenced by existing books or promotion plans.',
                409
            );
        }

        PublicCatalogCache::forgetCatalog();

        return ApiResponse::successResponse([
            'message' => 'Genre deleted successfully.',
        ]);
    }
}
