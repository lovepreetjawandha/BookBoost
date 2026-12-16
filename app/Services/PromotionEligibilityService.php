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

        $cooldownDays = max(0, (int) ($plan->cooldown_days ?? 30));
        $bookBlock = $this->getBookPromotionBlock($book, $cooldownDays, forceQuery: true);
        if ($bookBlock !== null) {
            throw ValidationException::withMessages([
                'book_token' => [$bookBlock['reason']],
                'promotion_date' => [$bookBlock['reason']],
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
     * Return active, upcoming-scheduled, or 30-day cooldown block metadata for a book, or null when eligible.
     *
     * @return ?array{blocked: bool, status: string, plan_name: string, promotion_date: string, promotion_ends_at: ?string, next_eligible_date: string, reason: string}
     */
    public function getBookPromotionBlock(Book $book, int $cooldownDays = 30, bool $forceQuery = false): ?array
    {
        $todayDay = $this->toCalendarDay($this->serverToday());
        $todayString = $todayDay->toDateString();
        $cutoffString = $cooldownDays > 0 ? $todayDay->subDays($cooldownDays)->toDateString() : $todayString;

        $paidOrders = (! $forceQuery && $book->relationLoaded('promotionOrders'))
            ? $book->promotionOrders->where('status', PromotionOrder::STATUS_PAID)->values()
            : $book->promotionOrders()
                ->where('status', PromotionOrder::STATUS_PAID)
                ->where(function (Builder $q) use ($todayString, $cutoffString, $cooldownDays): void {
                    $q->where('promotion_ends_at', '>', $todayString);
                    if ($cooldownDays > 0) {
                        $q->orWhere('promotion_date', '>', $cutoffString);
                    }
                })
                ->with('plan:id,name')
                ->orderByDesc('promotion_date')
                ->orderByDesc('id')
                ->get();

        $paidOrders->loadMissing('plan:id,name');

        $blocking = [];
        foreach ($paidOrders as $order) {
            if ($order->promotion_date === null) {
                continue;
            }

            $startDay = $this->toCalendarDay($order->promotion_date);
            $endsDay = $order->promotion_ends_at !== null ? $this->toCalendarDay($order->promotion_ends_at) : null;

            $isRunningOrFuture = $endsDay !== null && $endsDay->gt($todayDay);
            $isInCooldown = $cooldownDays > 0 && $startDay->addDays($cooldownDays)->gt($todayDay);

            if (! $isRunningOrFuture && ! $isInCooldown) {
                continue;
            }

            $nextEligibleDay = $startDay->addDays($cooldownDays);
            if ($endsDay !== null && $endsDay->gt($nextEligibleDay)) {
                $nextEligibleDay = $endsDay;
            }
            if ($nextEligibleDay->lte($todayDay)) {
                $nextEligibleDay = $todayDay->addDay();
            }

            $planName = $order->plan?->name ?? 'Promotion';

            if ($startDay->gt($todayDay)) {
                $status = 'scheduled';
                $reason = "This book already has a scheduled {$planName} promotion on {$startDay->format('M j, Y')}. Another promotion cannot be booked until {$nextEligibleDay->format('M j, Y')}.";
            } elseif ($isRunningOrFuture) {
                $status = 'active';
                $endLabel = $endsDay !== null ? $endsDay->format('M j, Y') : $startDay->format('M j, Y');
                $reason = "This book is currently featured under {$planName} (through {$endLabel}). Another promotion cannot be booked until {$nextEligibleDay->format('M j, Y')}.";
            } else {
                $status = 'cooldown';
                $reason = "This book was promoted under {$planName} on {$startDay->format('M j, Y')}. Another promotion cannot be booked until {$nextEligibleDay->format('M j, Y')} ({$cooldownDays}-day cooldown).";
            }

            $blocking[] = [
                'blocked' => true,
                'status' => $status,
                'plan_name' => $planName,
                'promotion_date' => $startDay->toDateString(),
                'promotion_ends_at' => $endsDay?->toDateString(),
                'next_eligible_date' => $nextEligibleDay->toDateString(),
                'reason' => $reason,
            ];
        }

        if ($blocking === []) {
            return null;
        }

        usort($blocking, fn (array $a, array $b): int => strcmp($b['next_eligible_date'], $a['next_eligible_date']));

        return $blocking[0];
    }

    /**
     * Resolve the earliest upcoming paid promotion summary for an author's book, or null.
     *
     * @return ?array{id: int, name: string, duration_days: int, promotion_date: ?string, promotion_ends_at: ?string}
     */
    public function getUpcomingPromotionSummary(Book $book): ?array
    {
        $todayDay = $this->toCalendarDay($this->serverToday());
        $order = null;

        if ($book->relationLoaded('upcomingPromotionOrder')) {
            $order = $book->upcomingPromotionOrder;
        } elseif ($book->relationLoaded('promotionOrders')) {
            $order = $book->promotionOrders
                ->filter(fn (PromotionOrder $item): bool => $item->status === PromotionOrder::STATUS_PAID
                    && $item->promotion_date !== null
                    && $this->toCalendarDay($item->promotion_date)->gt($todayDay))
                ->sortBy([['promotion_date', 'asc'], ['id', 'asc']])
                ->first();
        } else {
            $order = $book->upcomingPromotionOrder()->with('plan:id,name,duration_days')->first();
        }

        if ($order === null) {
            return null;
        }

        $order->loadMissing('plan:id,name,duration_days');
        $plan = $order->plan;
        if ($plan === null) {
            return null;
        }

        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'duration_days' => $plan->duration_days,
            'promotion_date' => $order->promotion_date?->toDateString(),
            'promotion_ends_at' => $order->promotion_ends_at?->toDateString(),
        ];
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
     * Constrain an Eloquent relation or query to lockable or cooldown-relevant promotion orders for author book views.
     *
     * @param  Builder<PromotionOrder>|HasMany<PromotionOrder, Book>  $query
     */
    public function constrainAuthorBookOrdersQuery(Builder|HasMany $query, int $cooldownDays = 30): void
    {
        $todayDay = $this->toCalendarDay($this->serverToday());
        $todayString = $todayDay->toDateString();
        $cutoffString = $todayDay->subDays(max(0, $cooldownDays))->toDateString();

        $query->where(function (Builder $windowQuery) use ($todayString, $cutoffString, $cooldownDays): void {
            $windowQuery->where('promotion_ends_at', '>', $todayString);

            if ($cooldownDays > 0) {
                $windowQuery->orWhere(function (Builder $paidCooldown) use ($cutoffString): void {
                    $paidCooldown->where('status', PromotionOrder::STATUS_PAID)
                        ->where('promotion_date', '>', $cutoffString);
                });
            }
        })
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
