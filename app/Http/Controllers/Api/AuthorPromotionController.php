<?php

namespace App\Http\Controllers\Api;

use App\Actions\Orders\ConfirmPromotionOrderAction;
use App\Actions\Orders\CreatePromotionOrderAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Author\CreateCheckoutRequest;
use App\Http\Resources\PromotionOrderResource;
use App\Http\Resources\PromotionPlanResource;
use App\Models\Book;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exposes author-scoped promotion plan listings, Stripe checkout initiation, confirmation, and order history.
 */
class AuthorPromotionController extends Controller
{
    /**
     * List the active fixed promotion plans ordered by duration.
     */
    public function plans(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PromotionOrder::class);

        $plans = PromotionPlan::query()
            ->active()
            ->orderBy('duration_days')
            ->orderBy('id')
            ->get();

        return ApiResponse::successResponse(
            PromotionPlanResource::collection($plans)->resolve($request)
        );
    }

    /**
     * Initiate a server-priced Stripe PaymentIntent checkout for an author's published book.
     */
    public function checkout(CreateCheckoutRequest $request, CreatePromotionOrderAction $createOrder): JsonResponse
    {
        $book = Book::where('public_token', (string) $request->validated('book_token'))->firstOrFail();
        $this->authorize('update', $book);

        $plan = PromotionPlan::findOrFail($request->integer('plan_id'));

        $result = $createOrder->execute(
            $request->user(),
            $book,
            $plan,
            (string) $request->input('promotion_date')
        );

        $result['order']->load([
            'book:id,public_token,title,cover_image,status',
            'plan:id,name,slug,price,duration_days',
        ]);

        return ApiResponse::successResponse([
            'order' => PromotionOrderResource::make($result['order']),
            'client_secret' => $result['client_secret'],
            'publishable_key' => $result['publishable_key'],
        ], null, 201);
    }

    /**
     * Verify a pending order's PaymentIntent with the payment gateway and mark it paid if succeeded.
     */
    public function confirm(PromotionOrder $order, ConfirmPromotionOrderAction $confirmOrder): JsonResponse
    {
        $this->authorize('confirm', $order);

        $confirmedOrder = $confirmOrder->execute($order);
        $confirmedOrder->load([
            'book:id,public_token,title,cover_image,status',
            'plan:id,name,slug,price,duration_days',
        ]);

        return ApiResponse::successResponse(PromotionOrderResource::make($confirmedOrder));
    }

    /**
     * Return a paginated list of the authenticated author's booked promotion orders, latest first.
     */
    public function myPromotions(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PromotionOrder::class);

        $rawPerPage = $request->input('per_page');
        $perPage = is_numeric($rawPerPage) ? max(1, min(50, (int) $rawPerPage)) : 12;
        $page = max(1, (int) $request->input('page', 1));

        $paginator = PromotionOrder::query()
            ->where('user_id', $request->user()->id)
            ->with([
                'book:id,public_token,title,cover_image,status',
                'plan:id,name,slug,price,duration_days',
            ])
            ->latest('created_at')
            ->latest('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return ApiResponse::successResponse(
            PromotionOrderResource::collection($paginator->items())->resolve($request),
            [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ]
        );
    }
}
