<?php

namespace App\Services;

use App\Models\Book;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\NewsletterSubscriber;
use App\Models\PromotionOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Renders reusable static campaign templates once per run and personalizes
 * delivery HTML/text payloads via fast placeholder substitution without Blade recompilation.
 */
class DailyPromotionTemplateRenderer
{
    private const MAX_BOOKS = 4;

    /**
     * In-instance cache of resolved book public tokens keyed by YYYY-MM-DD.
     *
     * @var array<string, list<string>>
     */
    private array $bookTokenCache = [];

    /**
     * Query up to 4 featured (or fallback latest published) books and render static HTML and text templates.
     *
     * @return array{subject: string, html: string, text: string, featured_count: int}
     */
    public function renderStaticTemplates(string $campaignDate): array
    {
        $date = CarbonImmutable::parse($campaignDate);
        $dateString = $date->toDateString();

        $featuredBooks = $this->buildFeaturedBooksQuery($date)->get();
        $featuredCount = $featuredBooks->count();

        $books = $featuredCount > 0
            ? $featuredBooks
            : $this->buildFallbackBooksQuery()->get();

        $this->bookTokenCache[$dateString] = $books
            ->pluck('public_token')
            ->filter(fn (mixed $token): bool => is_string($token) && $token !== '')
            ->values()
            ->all();

        $campaignDateLabel = $date->format('M j, Y');
        $subject = $featuredCount > 0
            ? "Today's Featured Reads on BookBoost — {$campaignDateLabel}"
            : "Fresh Picks on BookBoost — {$campaignDateLabel}";

        $viewData = [
            'books' => $books,
            'featuredCount' => $featuredCount,
            'campaignDateLabel' => $campaignDateLabel,
            'subjectLine' => $subject,
        ];

        return [
            'subject' => $subject,
            'html' => view('emails.daily-promotion', $viewData)->render(),
            'text' => view('emails.daily-promotion-text', $viewData)->render(),
            'featured_count' => $featuredCount,
        ];
    }

    /**
     * Substitute per-delivery tracking and unsubscribe URLs into pre-rendered templates without Blade compilation.
     *
     * @return array{subject: string, html: string, text: string, unsubscribe_url: string}
     */
    public function personalizeForDelivery(
        DailyCampaign $campaign,
        DailyCampaignDelivery $delivery,
        NewsletterSubscriber $subscriber,
    ): array {
        $baseUrl = rtrim((string) config('app.url'), '/');
        $deliveryToken = rawurlencode((string) $delivery->public_token);
        $unsubscribeToken = rawurlencode((string) $subscriber->unsubscribe_token);

        $openPixelUrl = "{$baseUrl}/api/public/campaigns/track/open/{$deliveryToken}";
        $ctaCatalogUrl = "{$baseUrl}/api/public/campaigns/track/click/{$deliveryToken}?target=/books";
        $unsubscribeUrl = "{$baseUrl}/unsubscribe/{$unsubscribeToken}?delivery={$deliveryToken}";

        $rawHtml = (string) $campaign->rendered_html;
        $rawText = (string) $campaign->rendered_text;

        $textReplacements = [
            '__OPEN_PIXEL_URL__' => $openPixelUrl,
            '__CTA_CATALOG_URL__' => $ctaCatalogUrl,
            '__UNSUBSCRIBE_URL__' => $unsubscribeUrl,
        ];

        if (str_contains($rawHtml, '__BOOK_URL_') || str_contains($rawText, '__BOOK_URL_')) {
            $dateString = $campaign->campaign_date?->toDateString()
                ?? CarbonImmutable::today()->toDateString();
            $bookTokens = $this->resolveBookTokensForDate($dateString);

            for ($index = 0; $index < self::MAX_BOOKS; $index++) {
                $bookToken = $bookTokens[$index] ?? null;
                $textReplacements["__BOOK_URL_{$index}__"] = is_string($bookToken) && $bookToken !== ''
                    ? "{$baseUrl}/api/public/campaigns/track/click/{$deliveryToken}?target=/books/".rawurlencode($bookToken)
                    : $ctaCatalogUrl;
            }
        }

        $htmlReplacements = array_map(static fn (string $url): string => e($url), $textReplacements);

        return [
            'subject' => (string) $campaign->subject,
            'html' => strtr($rawHtml, $htmlReplacements),
            'text' => strtr($rawText, $textReplacements),
            'unsubscribe_url' => $unsubscribeUrl,
        ];
    }

    /**
     * Resolve ordered book public_tokens for a campaign date with per-instance memoization.
     *
     * @return list<string>
     */
    private function resolveBookTokensForDate(string $dateString): array
    {
        if (isset($this->bookTokenCache[$dateString])) {
            return $this->bookTokenCache[$dateString];
        }

        $date = CarbonImmutable::parse($dateString);

        /** @var Collection<int, Book> $featured */
        $featured = $this->buildFeaturedBooksQuery($date, ['books.id', 'books.public_token'])->get();
        $books = $featured->isNotEmpty()
            ? $featured
            : $this->buildFallbackBooksQuery(['books.id', 'books.public_token'])->get();

        $tokens = $books
            ->pluck('public_token')
            ->filter(fn (mixed $token): bool => is_string($token) && $token !== '')
            ->values()
            ->all();

        $this->bookTokenCache[$dateString] = $tokens;

        return $tokens;
    }

    /**
     * Build the base query for up to 4 published featured books active on the given date.
     *
     * @param  list<string>|null  $columns
     * @return Builder<Book>
     */
    private function buildFeaturedBooksQuery(CarbonImmutable $date, ?array $columns = null): Builder
    {
        $dateString = $date->toDateString();

        $query = Book::query()
            ->published()
            ->withActivePromotion($date)
            ->select($columns ?? ['books.*'])
            ->selectRaw(
                '(SELECT MAX(po.paid_at) FROM promotion_orders po WHERE po.book_id = books.id AND po.status = ? AND po.promotion_date <= ? AND po.promotion_ends_at > ?) as latest_paid_at',
                [PromotionOrder::STATUS_PAID, $dateString, $dateString]
            )
            ->orderByDesc('latest_paid_at')
            ->orderByDesc('books.created_at')
            ->orderByDesc('books.id')
            ->limit(self::MAX_BOOKS);

        if ($columns === null) {
            $query->with(['author:id,name', 'genre:id,name,slug']);
        }

        return $query;
    }

    /**
     * Build the fallback query for up to 4 latest published books when no paid promotions are active.
     *
     * @param  list<string>|null  $columns
     * @return Builder<Book>
     */
    private function buildFallbackBooksQuery(?array $columns = null): Builder
    {
        $query = Book::query()
            ->published()
            ->select($columns ?? ['books.*'])
            ->orderByDesc('books.created_at')
            ->orderByDesc('books.id')
            ->limit(self::MAX_BOOKS);

        if ($columns === null) {
            $query->with(['author:id,name', 'genre:id,name,slug']);
        }

        return $query;
    }
}
