<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BookResource;
use App\Models\Book;
use App\Models\PromotionOrder;
use App\Services\PublicCatalogCache;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exposes read-only public catalog endpoints with dynamic promotion ranking.
 */
class PublicBookController extends Controller
{
    /**
     * List published books ranked with active paid promotions first, supporting search and featured mode.
     */
    public function index(Request $request, PublicCatalogCache $catalogCache): JsonResponse
    {
        $today = CarbonImmutable::today();
        $todayString = $today->toDateString();
        $rawSearch = $request->input('search');
        $search = is_string($rawSearch) ? trim(mb_scrub($rawSearch, 'UTF-8')) : '';
        $featured = $request->boolean('featured');
        $rawPerPage = $request->input('per_page');
        $perPage = is_numeric($rawPerPage) ? max(1, min(50, (int) $rawPerPage)) : 12;
        $page = max(1, (int) $request->input('page', 1));

        $scope = $featured ? 'featured' : 'catalog';
        $params = $featured
            ? ['featured' => true, 'search' => $search]
            : ['page' => $page, 'per_page' => $perPage, 'search' => $search];

        $payload = $catalogCache->remember($scope, $params, function () use (
            $todayString,
            $search,
            $featured,
            $perPage,
            $page,
            $request
        ): array {
            $query = Book::query()
                ->published()
                ->with([
                    'author:id,name',
                    'genre:id,name,slug',
                    'activePromotionOrder.plan:id,name,duration_days',
                ])
                ->select('books.*')
                ->selectRaw(
                    'EXISTS (SELECT 1 FROM promotion_orders po WHERE po.book_id = books.id AND po.status = ? AND po.promotion_date <= ? AND po.promotion_ends_at > ?) as is_featured',
                    [PromotionOrder::STATUS_PAID, $todayString, $todayString]
                )
                ->selectRaw(
                    '(SELECT MAX(po.paid_at) FROM promotion_orders po WHERE po.book_id = books.id AND po.status = ? AND po.promotion_date <= ? AND po.promotion_ends_at > ?) as latest_paid_at',
                    [PromotionOrder::STATUS_PAID, $todayString, $todayString]
                );

            if ($search !== '') {
                $escaped = addcslashes($search, '%_\\');
                $like = "%{$escaped}%";

                $query->where(function (Builder $subQuery) use ($like): void {
                    $subQuery->where('books.title', 'like', $like)
                        ->orWhere('books.description', 'like', $like)
                        ->orWhereHas('author', function (Builder $authorQuery) use ($like): void {
                            $authorQuery->where('name', 'like', $like);
                        });
                });
            }

            $query->orderByDesc('is_featured')
                ->orderByDesc('latest_paid_at')
                ->orderByDesc('books.created_at')
                ->orderByDesc('books.id');

            if ($featured) {
                $books = $query->limit(4)->get();

                return [
                    'data' => BookResource::collection($books)->resolve($request),
                    'meta' => [
                        'count' => $books->count(),
                        'featured' => true,
                    ],
                ];
            }

            $paginator = $query->paginate($perPage, ['*'], 'page', $page);

            return [
                'data' => BookResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ];
        }, $today);

        return ApiResponse::successResponse($payload['data'], $payload['meta']);
    }

    /**
     * Return full public detail for a published book, hiding drafts with 404.
     */
    public function show(Book $book): JsonResponse
    {
        if ($book->status !== Book::STATUS_PUBLISHED) {
            return ApiResponse::errorResponse('Book not found.', 404);
        }

        $book->load([
            'author:id,name',
            'genre:id,name,slug',
            'activePromotionOrder.plan:id,name,duration_days',
        ]);

        return ApiResponse::successResponse(BookResource::make($book));
    }
}
