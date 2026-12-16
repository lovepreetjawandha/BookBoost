<?php

namespace App\Services;

use App\Models\Book;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * Evaluates promotion plan eligibility, 30-day cooldown scheduling windows, and active promotion edit locks.
 */
class PromotionEligibilityService
{
    /**
     * Return the authoritative server calendar date.
     */
    public function serverToday(): CarbonImmutable
    {
        return CarbonImmutable::today();
    }

    /**
     * Evaluate whether a book satisfies a promotion plan's static rules (active status, genre, free-book price).
     *
     * @return array{eligible: bool, reason: ?string}
     */
    public function evaluatePlanForBook(Book $book, PromotionPlan $plan): array
    {
        if (! $plan->active) {
            return [
                'eligible' => false,
                'reason' => 'This promotion plan is currently inactive.',
            ];
        }

        if (! $plan->all_genres) {
            $genreMatches = $book->genre_id !== null && (
                $plan->relationLoaded('genres')
                    ? $plan->genres->contains('id', $book->genre_id)
                    : $plan->genres()->where('genres.id', $book->genre_id)->exists()
            );

            if (! $genreMatches) {
                return [
                    'eligible' => false,
                    'reason' => "This promotion plan is not eligible for the book's genre.",
                ];
            }
        }

        if ($plan->requires_free_book && bccomp($this->normalizePrice($book->price), '0.00', 2) > 0) {
            return [
                'eligible' => false,
                'reason' => 'This promotion plan requires the book price to be $0.00.',
            ];
        }

        return [
            'eligible' => true,
            'reason' => null,
        ];
    }

    /**
     * Return all active or upcoming 30-day cooldown date windows from paid promotion orders for a book.
     *
     * @return list<array{start_date: string, end_date: string, source_promotion_date: string, plan_name: string}>
     */
    public function getBlockedWindowsForBook(Book $book, int $cooldownDays = 30): array
    {
        if ($cooldownDays <= 0) {
            return [];
        }

        $today = $this->toCalendarDay($this->serverToday());
        $cutoffDate = $today->subDays($cooldownDays)->toDateString();

        $paidOrders = $book->relationLoaded('promotionOrders')
            ? $book->promotionOrders
                ->filter(function (PromotionOrder $order) use ($today, $cooldownDays): bool {
                    if ($order->status !== PromotionOrder::STATUS_PAID || $order->promotion_date === null) {
                        return false;
                    }

                    $orderStart = $this->toCalendarDay($order->promotion_date);

                    return $orderStart->addDays($cooldownDays - 1)->gte($today);
                })
                ->sortBy([['promotion_date', 'asc'], ['id', 'asc']])
                ->values()
            : $book->promotionOrders()
                ->where('status', PromotionOrder::STATUS_PAID)
                ->where('promotion_date', '>', $cutoffDate)
                ->with('plan:id,name')
                ->orderBy('promotion_date')
                ->orderBy('id')
                ->get();

        $paidOrders->loadMissing('plan:id,name');

        return $paidOrders
            ->filter(fn (PromotionOrder $order): bool => $order->promotion_date !== null)
            ->map(function (PromotionOrder $order) use ($cooldownDays): array {
                $orderStart = $this->toCalendarDay($order->promotion_date);

                return [
                    'start_date' => $orderStart->subDays($cooldownDays - 1)->toDateString(),
                    'end_date' => $orderStart->addDays($cooldownDays - 1)->toDateString(),
                    'source_promotion_date' => $orderStart->toDateString(),
                    'plan_name' => $order->plan?->name ?? 'Promotion',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Validate that a book, plan, and candidate start date satisfy all scheduling and eligibility rules.
     *
     * @throws ValidationException
     */
    public function assertEligibleForCheckout(Book $book, PromotionPlan $plan, CarbonImmutable $date): void
    {
        if ($book->status === Book::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'book_token' => ['Only published books can be promoted.'],
            ]);
        }

        $evaluation = $this->evaluatePlanForBook($book, $plan);
        if (! $evaluation['eligible']) {
            throw ValidationException::withMessages([
                'plan_id' => [$evaluation['reason'] ?? 'This book is not eligible for the selected promotion plan.'],
            ]);
        }

        $candidateDay = $this->toCalendarDay($date);
        $todayDay = $this->toCalendarDay($this->serverToday());

        if ($candidateDay->lt($todayDay)) {
            throw ValidationException::withMessages([
                'promotion_date' => ['Promotion date cannot be in the past.'],
            ]);
        }

        if (is_array($plan->allowed_weekdays) && $plan->allowed_weekdays !== []) {
            $allowedWeekdays = array_map('intval', $plan->allowed_weekdays);

            if (! in_array($candidateDay->dayOfWeekIso, $allowedWeekdays, true)) {
                throw ValidationException::withMessages([
                    'promotion_date' => ['The selected promotion plan is not available on this weekday.'],
                ]);
            }
        }

        $cooldownDays = max(0, (int) ($plan->cooldown_days ?? 30));
        if ($cooldownDays === 0) {
            return;
        }

        $paidOrders = $book->promotionOrders()
            ->where('status', PromotionOrder::STATUS_PAID)
            ->with('plan:id,name')
            ->orderBy('promotion_date')
            ->orderBy('id')
            ->get();

        foreach ($paidOrders as $order) {
            if ($order->promotion_date === null) {
                continue;
            }

            $orderStartDay = $this->toCalendarDay($order->promotion_date);
            if (abs($candidateDay->diffInDays($orderStartDay)) < $cooldownDays) {
                $planName = $order->plan?->name ?? 'another promotion';

                throw ValidationException::withMessages([
                    'promotion_date' => [
                        "This book already has a paid promotion ({$planName}) on {$orderStartDay->toDateString()}. Promotions must be at least {$cooldownDays} days apart.",
                    ],
                ]);
            }
        }
    }

    /**
     * Compute active/upcoming promotion edit-lock metadata for a book, or null when unlocked.
     *
     * @return ?array{locked_fields: list<string>, reason: string, orders: list<array<string, mixed>>}
     */
    public function getBookEditLock(Book $book): ?array
    {
        $orders = $this->resolveLockableOrders($book);

        if ($orders->isEmpty()) {
            return null;
        }

        $lockedFields = ['status'];
        $orderSummaries = [];

        foreach ($orders as $order) {
            $plan = $order->plan;
            $allGenres = (bool) ($plan?->all_genres ?? false);
            $requiresFreeBook = (bool) ($plan?->requires_free_book ?? false);

            if ($plan !== null && ! $allGenres && ! in_array('genre_id', $lockedFields, true)) {
                $lockedFields[] = 'genre_id';
            }

            if ($requiresFreeBook && ! in_array('price', $lockedFields, true)) {
                $lockedFields[] = 'price';
            }

            $allowedGenreIds = $plan !== null && ! $allGenres
                ? $plan->genres->pluck('id')->map(fn ($id): int => (int) $id)->values()->all()
                : [];

            $orderSummaries[] = [
                'public_token' => $order->public_token,
                'status' => $order->status,
                'promotion_date' => $order->promotion_date?->toDateString(),
                'promotion_ends_at' => $order->promotion_ends_at?->toDateString(),
                'plan_id' => $order->plan_id,
                'plan_name' => $plan?->name,
                'all_genres' => $allGenres,
                'requires_free_book' => $requiresFreeBook,
                'allowed_genre_ids' => $allowedGenreIds,
            ];
        }

        return [
            'locked_fields' => $lockedFields,
            'reason' => 'Some fields are locked while this book has an active, upcoming, or pending promotion.',
            'orders' => $orderSummaries,
        ];
    }

    /**
     * Validate that proposed book attribute changes do not violate any active or live-pending promotion locks.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws ValidationException
     */
    public function assertBookUpdateAllowed(Book $lockedBook, array $attributes): void
    {
        $orders = $this->resolveLockableOrders($lockedBook, forceQuery: true);

        if ($orders->isEmpty()) {
            return;
        }

        $errors = [];

        if (array_key_exists('status', $attributes) && $attributes['status'] === Book::STATUS_DRAFT) {
            $errors['status'] = ['Status cannot be changed to draft while a promotion is pending, upcoming, or active.'];
        }

        if (array_key_exists('genre_id', $attributes) && $attributes['genre_id'] !== null) {
            $newGenreId = (int) $attributes['genre_id'];
            $currentGenreId = $lockedBook->genre_id !== null ? (int) $lockedBook->genre_id : null;

            if ($newGenreId !== $currentGenreId) {
                foreach ($orders as $order) {
                    $plan = $order->plan;
                    if ($plan !== null && ! $plan->all_genres && ! $plan->genres->contains('id', $newGenreId)) {
                        $errors['genre_id'] = [
                            "Genre cannot be changed away from {$plan->name}'s allowed genres while a promotion is pending, upcoming, or active.",
                        ];
                        break;
                    }
                }
            }
        }

        if (array_key_exists('price', $attributes) && bccomp($this->normalizePrice($attributes['price']), '0.00', 2) > 0) {
            foreach ($orders as $order) {
                if ($order->plan?->requires_free_book) {
                    $errors['price'] = [
                        "Price cannot be raised above $0.00 while a {$order->plan->name} promotion is pending, upcoming, or active.",
                    ];
                    break;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Constrain an Eloquent relation or query to paid or live-pending orders whose promotion has not ended.
     *
     * @param  Builder<PromotionOrder>|HasMany<PromotionOrder, Book>  $query
     */
    public function constrainLockableOrdersQuery(Builder|HasMany $query): void
    {
        $todayString = $this->serverToday()->toDateString();

        $query->where('promotion_ends_at', '>', $todayString)
            ->where(function (Builder $statusQuery): void {
                $statusQuery->where('status', PromotionOrder::STATUS_PAID)
                    ->orWhere(function (Builder $pendingQuery): void {
                        $pendingQuery->pendingActive();
                    });
            })
            ->with('plan.genres:id,name,slug')
            ->orderBy('promotion_date')
            ->orderBy('id');
    }

    /**
     * @return EloquentCollection<int, PromotionOrder>
     */
    private function resolveLockableOrders(Book $book, bool $forceQuery = false): EloquentCollection
    {
        if (! $forceQuery && $book->relationLoaded('promotionOrders')) {
            $todayDay = $this->toCalendarDay($this->serverToday());
            $now = now();

            $filtered = $book->promotionOrders
                ->filter(function (PromotionOrder $order) use ($todayDay, $now): bool {
                    if ($order->promotion_ends_at === null || ! $this->toCalendarDay($order->promotion_ends_at)->gt($todayDay)) {
                        return false;
                    }

                    if ($order->status === PromotionOrder::STATUS_PAID) {
                        return true;
                    }

                    return $order->status === PromotionOrder::STATUS_PENDING
                        && ($order->expires_at === null || $order->expires_at->gt($now));
                })
                ->sortBy([['promotion_date', 'asc'], ['id', 'asc']])
                ->values();

            if ($filtered->isNotEmpty()) {
                $filtered->loadMissing('plan.genres:id,name,slug');
            }

            return $filtered;
        }

        $query = $book->promotionOrders();
        $this->constrainLockableOrdersQuery($query);

        return $query->get();
    }

    private function toCalendarDay(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d', $date->toDateString(), 'UTC')->startOfDay();
    }

    private function normalizePrice(mixed $price): string
    {
        if (is_int($price) || is_float($price) || is_numeric($price)) {
            return number_format((float) $price, 2, '.', '');
        }

        return '0.00';
    }
}
