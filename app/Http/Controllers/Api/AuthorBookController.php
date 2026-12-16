<?php

namespace App\Http\Controllers\Api;

use App\Actions\Books\DeleteBookAction;
use App\Actions\Books\StoreCoverImageAction;
use App\Actions\Books\UpdateBookAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Author\StoreBookRequest;
use App\Http\Requests\Author\UpdateBookRequest;
use App\Http\Resources\BookResource;
use App\Http\Resources\GenreResource;
use App\Models\Book;
use App\Models\Genre;
use App\Services\PromotionEligibilityService;
use App\Services\PublicCatalogCache;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Exposes author-scoped CRUD endpoints for managing their own books and cover images.
 */
class AuthorBookController extends Controller
{
    /**
     * List active genres ordered alphabetically for author book creation and editing.
     */
    public function genres(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Book::class);

        $genres = Genre::query()
            ->active()
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return ApiResponse::successResponse(
            GenreResource::collection($genres)->resolve($request)
        );
    }

    /**
     * Return a paginated list of the authenticated author's books, latest first.
     */
    public function index(Request $request, PromotionEligibilityService $eligibilityService): JsonResponse
    {
        $this->authorize('viewAny', Book::class);

        $rawPerPage = $request->input('per_page');
        $perPage = is_numeric($rawPerPage) ? max(1, min(50, (int) $rawPerPage)) : 12;
        $page = max(1, (int) $request->input('page', 1));

        $paginator = Book::query()
            ->where('user_id', $request->user()->id)
            ->with($this->authorBookRelations($eligibilityService))
            ->latest('created_at')
            ->latest('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return ApiResponse::successResponse(
            BookResource::collection($paginator->items())->resolve($request),
            [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ]
        );
    }

    /**
     * Create a new book for the authenticated author with an optional validated cover image.
     */
    public function store(
        StoreBookRequest $request,
        StoreCoverImageAction $storeCoverImage,
        PromotionEligibilityService $eligibilityService,
    ): JsonResponse {
        $this->authorize('create', Book::class);

        $validated = $request->validated();
        $coverPath = $request->hasFile('cover_image')
            ? $storeCoverImage->storeOnly($request->file('cover_image'))
            : null;

        try {
            $book = DB::transaction(fn (): Book => Book::create([
                'user_id' => $request->user()->id,
                'genre_id' => (int) $validated['genre_id'],
                'title' => $validated['title'],
                'description' => $validated['description'],
                'price' => $validated['price'],
                'status' => $validated['status'] ?? Book::STATUS_PUBLISHED,
                'cover_image' => $coverPath,
            ]));
        } catch (Throwable $e) {
            $storeCoverImage->delete($coverPath);
            throw $e;
        }

        PublicCatalogCache::forgetCatalog();

        $book->load($this->authorBookRelations($eligibilityService));

        return ApiResponse::successResponse(BookResource::make($book), null, 201);
    }

    /**
     * Return details for a single book owned by the authenticated author.
     */
    public function show(Book $book, PromotionEligibilityService $eligibilityService): JsonResponse
    {
        $this->authorize('view', $book);

        $book->load($this->authorBookRelations($eligibilityService));

        return ApiResponse::successResponse(BookResource::make($book));
    }

    /**
     * Update an author's own book, optionally replacing its private cover image.
     */
    public function update(
        UpdateBookRequest $request,
        Book $book,
        StoreCoverImageAction $storeCoverImage,
        UpdateBookAction $updateBook,
        PromotionEligibilityService $eligibilityService,
    ): JsonResponse {
        $this->authorize('update', $book);

        $validated = $request->validated();
        $attributes = [
            'genre_id' => (int) $validated['genre_id'],
            'title' => $validated['title'],
            'description' => $validated['description'],
            'price' => $validated['price'],
        ];

        if (array_key_exists('status', $validated)) {
            $attributes['status'] = $validated['status'];
        }

        $previousCoverPath = $book->cover_image;
        $newCoverPath = null;

        if ($request->hasFile('cover_image')) {
            $newCoverPath = $storeCoverImage->storeOnly($request->file('cover_image'));
            $attributes['cover_image'] = $newCoverPath;
        }

        try {
            $book = $updateBook->execute($book, $attributes);
        } catch (Throwable $e) {
            $storeCoverImage->delete($newCoverPath);
            throw $e;
        }

        if ($newCoverPath !== null && $previousCoverPath !== $newCoverPath) {
            $storeCoverImage->delete($previousCoverPath);
        }

        PublicCatalogCache::forgetCatalog();

        $book->load($this->authorBookRelations($eligibilityService));

        return ApiResponse::successResponse(BookResource::make($book));
    }

    /**
     * Delete an author's own book if it has no paid promotion orders.
     */
    public function destroy(Book $book, DeleteBookAction $deleteBook): JsonResponse
    {
        $this->authorize('delete', $book);

        $deleteBook->execute($book);

        return ApiResponse::successResponse([
            'message' => 'Book deleted successfully.',
        ]);
    }

    /**
     * Build eager-load relations for author book responses without N+1 queries.
     *
     * @return array<int|string, mixed>
     */
    private function authorBookRelations(PromotionEligibilityService $eligibilityService): array
    {
        return [
            'author:id,name',
            'genre:id,name,slug',
            'activePromotionOrder.plan:id,name,duration_days',
            'promotionOrders' => static function ($query) use ($eligibilityService): void {
                $eligibilityService->constrainAuthorBookOrdersQuery($query);
            },
        ];
    }
}
