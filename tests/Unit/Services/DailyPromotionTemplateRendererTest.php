<?php

use App\Models\Book;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\Genre;
use App\Models\NewsletterSubscriber;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\DailyPromotionTemplateRenderer;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;

function createTemplateTestAuthor(string $name = 'Elena Vance'): User
{
    $user = new User([
        'name' => $name,
        'email' => 'tpl-author-'.uniqid('', true).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $user->role = User::ROLE_AUTHOR;
    $user->save();

    return $user;
}

function createTemplateTestGenre(string $slug = 'speculative-fiction', string $name = 'Speculative Fiction'): Genre
{
    return Genre::updateOrCreate(
        ['slug' => $slug],
        ['name' => $name, 'active' => true]
    );
}

function createTemplateTestPlan(): PromotionPlan
{
    return PromotionPlan::updateOrCreate(
        ['slug' => 'daily-spotlight-test'],
        [
            'name' => 'Daily Spotlight',
            'price' => '19.00',
            'duration_days' => 1,
            'description' => 'Featured daily placement.',
            'active' => true,
            'all_genres' => true,
            'requires_free_book' => false,
            'allowed_weekdays' => null,
            'cooldown_days' => 30,
        ]
    );
}

function createTemplateTestBook(
    User $author,
    Genre $genre,
    string $title,
    string $status = Book::STATUS_PUBLISHED,
    string $price = '4.99',
    string $description = 'A taut literary thriller set on the North Sea.'
): Book {
    return Book::create([
        'user_id' => $author->id,
        'genre_id' => $genre->id,
        'title' => $title,
        'description' => $description,
        'price' => $price,
        'status' => $status,
    ]);
}

function attachPaidPromotion(Book $book, PromotionPlan $plan, string $startDate, string $endDate, string $status = PromotionOrder::STATUS_PAID): PromotionOrder
{
    return PromotionOrder::create([
        'user_id' => $book->user_id,
        'book_id' => $book->id,
        'plan_id' => $plan->id,
        'promotion_date' => $startDate,
        'promotion_ends_at' => $endDate,
        'amount' => $plan->price,
        'status' => $status,
        'paid_at' => $status === PromotionOrder::STATUS_PAID ? now() : null,
    ]);
}

test('renderStaticTemplates picks up to 4 published featured books overlapping campaign date and injects placeholders', function () {
    Book::query()->where('status', Book::STATUS_PUBLISHED)->update(['status' => Book::STATUS_DRAFT]);

    $author = createTemplateTestAuthor('Clara Ash');
    $genre = createTemplateTestGenre();
    $plan = createTemplateTestPlan();
    $campaignDate = '2099-07-10';

    $featuredBooks = [];
    for ($i = 1; $i <= 5; $i++) {
        $book = createTemplateTestBook($author, $genre, "Featured Volume {$i}");
        attachPaidPromotion($book, $plan, '2099-07-10', '2099-07-11', PromotionOrder::STATUS_PAID);
        $featuredBooks[] = $book;
    }

    $draftFeatured = createTemplateTestBook($author, $genre, 'Unpublished Draft Book', Book::STATUS_DRAFT);
    attachPaidPromotion($draftFeatured, $plan, '2099-07-10', '2099-07-11', PromotionOrder::STATUS_PAID);

    $pendingBook = createTemplateTestBook($author, $genre, 'Unpaid Pending Book');
    attachPaidPromotion($pendingBook, $plan, '2099-07-10', '2099-07-11', PromotionOrder::STATUS_PENDING);

    $expiredBook = createTemplateTestBook($author, $genre, 'Yesterday Expired Book');
    attachPaidPromotion($expiredBook, $plan, '2099-07-09', '2099-07-10', PromotionOrder::STATUS_PAID);

    $unpromotedBook = createTemplateTestBook($author, $genre, 'Regular Catalog Book');

    $renderer = app(DailyPromotionTemplateRenderer::class);
    $rendered = $renderer->renderStaticTemplates($campaignDate);

    expect($rendered)->toHaveKeys(['subject', 'html', 'text', 'featured_count'])
        ->and($rendered['featured_count'])->toBe(4)
        ->and($rendered['subject'])->not->toBe('')
        ->and($rendered['html'])->toContain('__OPEN_PIXEL_URL__')
        ->and($rendered['html'])->toContain('__CTA_CATALOG_URL__')
        ->and($rendered['html'])->toContain('__UNSUBSCRIBE_URL__')
        ->and($rendered['html'])->toContain('__BOOK_URL_0__')
        ->and($rendered['html'])->toContain('__BOOK_URL_3__')
        ->and($rendered['html'])->not->toContain('__BOOK_URL_4__')
        ->and($rendered['text'])->toContain('__CTA_CATALOG_URL__')
        ->and($rendered['text'])->toContain('__UNSUBSCRIBE_URL__')
        ->and($rendered['text'])->toContain('__BOOK_URL_0__')
        ->and($rendered['text'])->toContain('__BOOK_URL_3__')
        ->and($rendered['text'])->not->toContain('Unpublished Draft Book')
        ->and($rendered['text'])->not->toContain('Unpaid Pending Book')
        ->and($rendered['text'])->not->toContain('Yesterday Expired Book')
        ->and($rendered['text'])->not->toContain('Regular Catalog Book');
});

test('renderStaticTemplates falls back to up to 4 latest published books when none are featured and escapes html safely', function () {
    Book::query()->where('status', Book::STATUS_PUBLISHED)->update(['status' => Book::STATUS_DRAFT]);

    $author = createTemplateTestAuthor('Author <script>alert(1)</script>');
    $genre = createTemplateTestGenre();

    for ($i = 1; $i <= 5; $i++) {
        createTemplateTestBook(
            $author,
            $genre,
            "Fallback Book {$i} <img src=x onerror=alert(1)>",
            Book::STATUS_PUBLISHED,
            '0.00',
            'Story with <b>tags</b> & quotes.'
        );
    }
    createTemplateTestBook($author, $genre, 'Hidden Draft Fallback', Book::STATUS_DRAFT);

    $renderer = app(DailyPromotionTemplateRenderer::class);
    $rendered = $renderer->renderStaticTemplates('2099-08-01');

    expect($rendered['featured_count'])->toBe(0)
        ->and($rendered['html'])->toContain('__OPEN_PIXEL_URL__')
        ->and($rendered['html'])->toContain('__CTA_CATALOG_URL__')
        ->and($rendered['html'])->toContain('__UNSUBSCRIBE_URL__')
        ->and($rendered['html'])->toContain('__BOOK_URL_0__')
        ->and($rendered['html'])->toContain('__BOOK_URL_3__')
        ->and($rendered['html'])->not->toContain('__BOOK_URL_4__')
        ->and($rendered['html'])->not->toContain('<script>')
        ->and($rendered['html'])->not->toContain('<img src=x')
        ->and($rendered['html'])->not->toContain('Hidden Draft Fallback')
        ->and($rendered['text'])->toContain('__BOOK_URL_0__')
        ->and($rendered['text'])->not->toContain('Hidden Draft Fallback');
});

test('personalizeForDelivery substitutes safe tracking and unsubscribe urls using config app url without blade compilation', function () {
    Book::query()->where('status', Book::STATUS_PUBLISHED)->update(['status' => Book::STATUS_DRAFT]);
    config()->set('app.url', 'https://bookboost.example.org/');

    $author = createTemplateTestAuthor('Maren Solis');
    $genre = createTemplateTestGenre();
    $plan = createTemplateTestPlan();
    $campaignDate = '2099-09-12';

    $bookOne = createTemplateTestBook($author, $genre, 'The Amber Lighthouse');
    $bookTwo = createTemplateTestBook($author, $genre, 'Glass Meridian');
    attachPaidPromotion($bookOne, $plan, $campaignDate, '2099-09-13');
    attachPaidPromotion($bookTwo, $plan, $campaignDate, '2099-09-13');

    $renderer = app(DailyPromotionTemplateRenderer::class);
    $static = $renderer->renderStaticTemplates($campaignDate);

    $subscriber = NewsletterSubscriber::create([
        'email' => 'reader-'.uniqid('', true).'@bookboost.test',
        'subscribed_at' => now(),
    ]);

    $campaign = DailyCampaign::create([
        'campaign_date' => $campaignDate,
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => "daily:{$campaignDate}",
        'status' => DailyCampaign::STATUS_DISPATCHING,
        'subject' => $static['subject'],
        'rendered_html' => $static['html'],
        'rendered_text' => $static['text'],
    ]);

    $delivery = DailyCampaignDelivery::create([
        'campaign_id' => $campaign->id,
        'subscriber_id' => $subscriber->id,
        'recipient_email' => $subscriber->email,
        'status' => DailyCampaignDelivery::STATUS_PROCESSING,
    ]);

    // Ensure personalization never invokes Blade / View rendering.
    View::shouldReceive('make')->never();

    $personalized = $renderer->personalizeForDelivery($campaign, $delivery, $subscriber);

    $expectedOpenUrl = "https://bookboost.example.org/api/public/campaigns/track/open/{$delivery->public_token}";
    $expectedCtaUrl = "https://bookboost.example.org/api/public/campaigns/track/click/{$delivery->public_token}?target=/books";
    $expectedUnsubUrl = "https://bookboost.example.org/unsubscribe/{$subscriber->unsubscribe_token}?delivery={$delivery->public_token}";

    $expectedBookTokens = [$bookOne->public_token, $bookTwo->public_token];

    expect($personalized)->toHaveKeys(['subject', 'html', 'text', 'unsubscribe_url'])
        ->and($personalized['subject'])->toBe($campaign->subject)
        ->and($personalized['unsubscribe_url'])->toBe($expectedUnsubUrl)
        ->and($personalized['html'])->toContain($expectedOpenUrl)
        ->and($personalized['html'])->toContain($expectedCtaUrl)
        ->and($personalized['html'])->toContain($expectedUnsubUrl)
        ->and($personalized['html'])->not->toContain('__OPEN_PIXEL_URL__')
        ->and($personalized['html'])->not->toContain('__CTA_CATALOG_URL__')
        ->and($personalized['html'])->not->toContain('__UNSUBSCRIBE_URL__')
        ->and($personalized['html'])->not->toContain('__BOOK_URL_0__')
        ->and($personalized['html'])->not->toContain('__BOOK_URL_1__')
        ->and($personalized['html'])->not->toContain('localhost')
        ->and($personalized['text'])->toContain($expectedCtaUrl)
        ->and($personalized['text'])->toContain($expectedUnsubUrl)
        ->and($personalized['text'])->not->toContain('__CTA_CATALOG_URL__')
        ->and($personalized['text'])->not->toContain('__UNSUBSCRIBE_URL__')
        ->and($personalized['text'])->not->toContain('__BOOK_URL_0__');

    foreach ($expectedBookTokens as $token) {
        $bookTargetUrl = "https://bookboost.example.org/api/public/campaigns/track/click/{$delivery->public_token}?target=/books/{$token}";
        expect($personalized['html'])->toContain($bookTargetUrl)
            ->and($personalized['text'])->toContain($bookTargetUrl);
    }
});

test('renderStaticTemplates handles empty published catalog gracefully', function () {
    Book::query()->where('status', Book::STATUS_PUBLISHED)->update(['status' => Book::STATUS_DRAFT]);

    $renderer = app(DailyPromotionTemplateRenderer::class);
    $rendered = $renderer->renderStaticTemplates('2099-10-05');

    expect($rendered['featured_count'])->toBe(0)
        ->and($rendered['html'])->toContain('__OPEN_PIXEL_URL__')
        ->and($rendered['html'])->toContain('__CTA_CATALOG_URL__')
        ->and($rendered['html'])->toContain('__UNSUBSCRIBE_URL__')
        ->and($rendered['html'])->not->toContain('__BOOK_URL_0__')
        ->and($rendered['text'])->toContain('__CTA_CATALOG_URL__')
        ->and($rendered['text'])->toContain('__UNSUBSCRIBE_URL__');
});
