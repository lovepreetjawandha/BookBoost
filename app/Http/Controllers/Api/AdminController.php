<?php

namespace App\Http\Controllers\Api;

use App\Actions\Inquiries\ReplyToInquiryAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReplyInquiryRequest;
use App\Http\Resources\AuthorSummaryResource;
use App\Http\Resources\ContactInquiryResource;
use App\Http\Resources\PromotionOrderResource;
use App\Http\Resources\SubscriberResource;
use App\Models\ContactInquiry;
use App\Models\NewsletterSubscriber;
use App\Models\PromotionOrder;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exposes admin-scoped dashboard endpoints for authors, orders, inquiries, replies, and subscribers.
 */
class AdminController extends Controller
{
    /**
     * List registered authors with their book counts, latest first.
     */
    public function authors(Request $request): JsonResponse
    {
        [$perPage, $page] = $this->resolvePagination($request);

        $paginator = User::query()
            ->where('role', User::ROLE_AUTHOR)
            ->withCount('books')
            ->latest('created_at')
            ->latest('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return $this->paginatedResponse(
            $paginator,
            AuthorSummaryResource::collection($paginator->items())->resolve($request)
        );
    }

    /**
     * List promotion orders with author, book, and plan details, latest first.
     */
    public function orders(Request $request): JsonResponse
    {
        [$perPage, $page] = $this->resolvePagination($request);

        $paginator = PromotionOrder::query()
            ->with([
                'user:id,name,email',
                'book:id,public_token,title,cover_image,status',
                'plan:id,name,slug,price,duration_days',
            ])
            ->latest('created_at')
            ->latest('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return $this->paginatedResponse(
            $paginator,
            PromotionOrderResource::collection($paginator->items())->resolve($request)
        );
    }

    /**
     * List contact inquiries with optional status filtering, latest first.
     */
    public function inquiries(Request $request): JsonResponse
    {
        [$perPage, $page] = $this->resolvePagination($request);
        $status = $request->input('status');

        $query = ContactInquiry::query()
            ->with('repliedBy:id,name,email')
            ->latest('created_at')
            ->latest('id');

        if (in_array($status, [ContactInquiry::STATUS_PENDING, ContactInquiry::STATUS_REPLIED], true)) {
            $query->where('status', $status);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return $this->paginatedResponse(
            $paginator,
            ContactInquiryResource::collection($paginator->items())->resolve($request)
        );
    }

    /**
     * Send an email reply via Brevo, mark the inquiry replied, and write an admin audit log.
     */
    public function reply(
        ReplyInquiryRequest $request,
        ContactInquiry $inquiry,
        ReplyToInquiryAction $replyToInquiry
    ): JsonResponse {
        $updatedInquiry = $replyToInquiry->execute(
            $inquiry,
            $request->user(),
            (string) $request->validated('reply_message'),
            $request->ip()
        );

        return ApiResponse::successResponse(ContactInquiryResource::make($updatedInquiry));
    }

    /**
     * List newsletter subscribers ordered from newest subscription to oldest.
     */
    public function subscribers(Request $request): JsonResponse
    {
        [$perPage, $page] = $this->resolvePagination($request);

        $paginator = NewsletterSubscriber::query()
            ->orderByDesc('subscribed_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return $this->paginatedResponse(
            $paginator,
            SubscriberResource::collection($paginator->items())->resolve($request)
        );
    }

    /**
     * Extract bounded pagination inputs from the request.
     *
     * @return array{0: int, 1: int}
     */
    private function resolvePagination(Request $request): array
    {
        $rawPerPage = $request->input('per_page');
        $perPage = is_numeric($rawPerPage) ? max(1, min(50, (int) $rawPerPage)) : 12;
        $page = max(1, (int) $request->input('page', 1));

        return [$perPage, $page];
    }

    /**
     * Build a standardized paginated API success response.
     *
     * @param  array<int, mixed>  $items
     */
    private function paginatedResponse(LengthAwarePaginator $paginator, array $items): JsonResponse
    {
        return ApiResponse::successResponse($items, [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }
}
