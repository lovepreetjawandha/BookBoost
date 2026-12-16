<?php

use App\Models\Book;
use App\Models\Genre;
use App\Models\PromotionOrder;
use App\Models\PromotionPlan;
use App\Models\User;
use App\Services\PromotionEligibilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

function createEligibilityTestAuthor(string $prefix = 'elig-author'): User
{
    $user = new User([
        'name' => 'Eligibility Author',
        'email' => $prefix.'-'.uniqid('', true).'@bookboost.test',
        'password' => Hash::make('Password123!'),
    ]);
    $user->role = User::ROLE_AUTHOR;
    $user->save();

    return $user;
}

/**
 * @return array{genres: array<string, Genre>, plans: array<string, PromotionPlan>}
 */
function seedEligibilityCatalog(): array
{
    $romance = Genre::updateOrCreate(
        ['slug' => 'romance'],
        ['name' => 'Romance', 'active' => true]
    );
    $horror = Genre::updateOrCreate(
        ['slug' => 'horror'],
        ['name' => 'Horror', 'active' => true]
    );
    $childrens = Genre::updateOrCreate(
        ['slug' => 'childrens'],
        ['name' => "Children's", 'active' => true]
    );
    $fantasy = Genre::updateOrCreate(
        ['slug' => 'fantasy'],
        ['name' => 'Fantasy', 'active' => true]
    );

    $pillowtalk = PromotionPlan::updateOrCreate(
        ['slug' => 'pillowtalkbooks'],
        [
            'name' => 'Pillowtalkbooks',
            'price' => '19.00',
            'duration_days' => 1,
            'description' => 'Romance showcase.',
            'active' => true,
            'all_genres' => false,
            'requires_free_book' => false,
            'allowed_weekdays' => null,
            'cooldown_days' => 30,
        ]
    );
    $pillowtalk->genres()->sync([$romance->id]);

    $horrorStreet = PromotionPlan::updateOrCreate(
        ['slug' => '13-horror-street'],
        [
            'name' => '13 Horror Street',
            'price' => '29.00',
            'duration_days' => 1,
            'description' => 'Horror showcase.',
            'active' => true,
            'all_genres' => false,
            'requires_free_book' => false,
            'allowed_weekdays' => null,
            'cooldown_days' => 30,
        ]
    );
    $horrorStreet->genres()->sync([$horror->id]);

    $mommaSays = PromotionPlan::updateOrCreate(
        ['slug' => 'momma-says-read'],
        [
            'name' => 'Momma Says Read',
            'price' => '25.00',
            'duration_days' => 1,
            'description' => "Monday-only Children's showcase.",
            'active' => true,
            'all_genres' => false,
            'requires_free_book' => false,
            'allowed_weekdays' => [1],
            'cooldown_days' => 30,
        ]
    );
    $mommaSays->genres()->sync([$childrens->id]);

    $permaFree = PromotionPlan::updateOrCreate(
        ['slug' => 'perma-free'],
        [
            'name' => 'Perma Free',
            'price' => '15.00',
            'duration_days' => 1,
            'description' => 'Tuesday-only free book showcase.',
            'active' => true,
            'all_genres' => true,
            'requires_free_book' => true,
            'allowed_weekdays' => [2],
            'cooldown_days' => 30,
        ]
    );
    $permaFree->genres()->sync([]);

    return [
        'genres' => [
            'romance' => $romance,
            'horror' => $horror,
            'childrens' => $childrens,
            'fantasy' => $fantasy,
        ],
        'plans' => [
            'pillowtalkbooks' => $pillowtalk,
            '13-horror-street' => $horrorStreet,
            'momma-says-read' => $mommaSays,
            'perma-free' => $permaFree,
        ],
    ];
}

test('evaluatePlanForBook enforces genre, free book price, and active plan rules', function () {
    $catalog = seedEligibilityCatalog();
    $author = createEligibilityTestAuthor();
    $service = app(PromotionEligibilityService::class);

    $romanceBook = Book::create([
        'user_id' => $author->id,
        'genre_id' => $catalog['genres']['romance']->id,
        'title' => 'Hearts at Dusk',
        'description' => 'A romantic coastal novel.',
        'price' => '4.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    expect($service->evaluatePlanForBook($romanceBook, $catalog['plans']['pillowtalkbooks']))
        ->toBe(['eligible' => true, 'reason' => null]);

    $horrorEval = $service->evaluatePlanForBook($romanceBook, $catalog['plans']['13-horror-street']);
    expect($horrorEval['eligible'])->toBeFalse()
        ->and($horrorEval['reason'])->toBeString()->not->toBe('');

    $childrensEval = $service->evaluatePlanForBook($romanceBook, $catalog['plans']['momma-says-read']);
    expect($childrensEval['eligible'])->toBeFalse()
        ->and($childrensEval['reason'])->toBeString()->not->toBe('');

    // $0.01 book rejected on Perma Free
    $pennyBook = Book::create([
        'user_id' => $author->id,
        'genre_id' => $catalog['genres']['fantasy']->id,
        'title' => 'Almost Free Novel',
        'description' => 'Priced at one cent.',
        'price' => '0.01',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $pennyEval = $service->evaluatePlanForBook($pennyBook, $catalog['plans']['perma-free']);
    expect($pennyEval['eligible'])->toBeFalse()
        ->and($pennyEval['reason'])->toBeString()->not->toBe('');

    // $0.00 book of any genre accepted on Perma Free
    $freeFantasyBook = Book::create([
        'user_id' => $author->id,
        'genre_id' => $catalog['genres']['fantasy']->id,
        'title' => 'Free Realm Chronicles',
        'description' => 'Permanently free fantasy adventure.',
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    expect($service->evaluatePlanForBook($freeFantasyBook, $catalog['plans']['perma-free']))
        ->toBe(['eligible' => true, 'reason' => null]);

    // Inactive plan rejected even when genre & price match
    $inactivePlan = PromotionPlan::create([
        'name' => 'Retired Plan',
        'slug' => 'retired-plan-'.uniqid('', true),
        'price' => '19.00',
        'duration_days' => 1,
        'description' => 'Retired plan.',
        'active' => false,
        'all_genres' => true,
        'requires_free_book' => false,
        'allowed_weekdays' => null,
        'cooldown_days' => 30,
    ]);

    $inactiveEval = $service->evaluatePlanForBook($freeFantasyBook, $inactivePlan);
    expect($inactiveEval['eligible'])->toBeFalse()
        ->and($inactiveEval['reason'])->toBeString()->not->toBe('');
});

test('assertEligibleForCheckout enforces weekdays, future dates, 30-day cross-plan cooldown, and Option B', function () {
    $catalog = seedEligibilityCatalog();
    $author = createEligibilityTestAuthor('checkout-rules');
    $service = app(PromotionEligibilityService::class);
    $today = $service->serverToday();

    $nextMonday = $today->next(CarbonImmutable::MONDAY);
    $nextTuesday = $today->next(CarbonImmutable::TUESDAY);
    $nextWednesday = $nextTuesday->addDay();

    $childrensBook = Book::create([
        'user_id' => $author->id,
        'genre_id' => $catalog['genres']['childrens']->id,
        'title' => 'Storybook Morning',
        'description' => "A cheerful children's illustrated tale.",
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    // Momma Says Read rejects non-Monday (Tuesday) and accepts Monday
    expect(fn () => $service->assertEligibleForCheckout($childrensBook, $catalog['plans']['momma-says-read'], $nextTuesday))
        ->toThrow(ValidationException::class);

    $service->assertEligibleForCheckout($childrensBook, $catalog['plans']['momma-says-read'], $nextMonday);

    // Perma Free rejects non-Tuesday (Monday/Wednesday) and accepts Tuesday
    expect(fn () => $service->assertEligibleForCheckout($childrensBook, $catalog['plans']['perma-free'], $nextMonday))
        ->toThrow(ValidationException::class);
    expect(fn () => $service->assertEligibleForCheckout($childrensBook, $catalog['plans']['perma-free'], $nextWednesday))
        ->toThrow(ValidationException::class);

    $service->assertEligibleForCheckout($childrensBook, $catalog['plans']['perma-free'], $nextTuesday);

    // Rejects past date
    $pastMonday = $today->previous(CarbonImmutable::MONDAY);
    expect(fn () => $service->assertEligibleForCheckout($childrensBook, $catalog['plans']['momma-says-read'], $pastMonday))
        ->toThrow(ValidationException::class);

    // Cross-package 30-day cooldown + strict anti-bypass lock:
    // While an active or scheduled paid promotion exists, the book is blocked from any new promotion booking
    $anchorTuesday = $today->addDays(40)->next(CarbonImmutable::TUESDAY);
    $paidOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $childrensBook->id,
        'plan_id' => $catalog['plans']['perma-free']->id,
        'promotion_date' => $anchorTuesday,
        'promotion_ends_at' => $anchorTuesday->addDay(),
        'amount' => '15.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_elig_paid_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $block = $service->getBookPromotionBlock($childrensBook);
    expect($block)->not->toBeNull()
        ->and($block['blocked'])->toBeTrue()
        ->and($block['status'])->toBe('scheduled')
        ->and($block['next_eligible_date'])->toBe($anchorTuesday->addDays(30)->toDateString());

    // Blocked windows include this paid order (-29 .. +29)
    $windows = $service->getBlockedWindowsForBook($childrensBook);
    expect($windows)->toHaveCount(1)
        ->and($windows[0])->toBe([
            'start_date' => $anchorTuesday->subDays(29)->toDateString(),
            'end_date' => $anchorTuesday->addDays(29)->toDateString(),
            'source_promotion_date' => $anchorTuesday->toDateString(),
            'plan_name' => 'Perma Free',
        ]);

    // Any attempt while scheduled (even -30 or +30 days out) is rejected to prevent direct bypass
    expect(fn () => $service->assertEligibleForCheckout($childrensBook, $catalog['plans']['momma-says-read'], $anchorTuesday->subDay()))
        ->toThrow(ValidationException::class);
    expect(fn () => $service->assertEligibleForCheckout($childrensBook, $catalog['plans']['momma-says-read'], $anchorTuesday->addDays(34)))
        ->toThrow(ValidationException::class);

    // Test exact day-29 cooldown block vs day-30 unlock as calendar time advances
    $romanceFreeBook = Book::create([
        'user_id' => $author->id,
        'genre_id' => $catalog['genres']['romance']->id,
        'title' => 'Midnight Letters',
        'description' => 'Free romance novella.',
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $anchorDate = $today;
    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $romanceFreeBook->id,
        'plan_id' => $catalog['plans']['perma-free']->id,
        'promotion_date' => $anchorDate,
        'promotion_ends_at' => $anchorDate->addDay(),
        'amount' => '15.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_elig_rom_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    try {
        // Active today -> status 'active', blocked
        expect($service->getBookPromotionBlock($romanceFreeBook)['status'])->toBe('active');
        expect(fn () => $service->assertEligibleForCheckout($romanceFreeBook, $catalog['plans']['pillowtalkbooks'], $anchorDate->addDays(30)))
            ->toThrow(ValidationException::class);

        // Day +29 -> status 'cooldown', still blocked
        CarbonImmutable::setTestNow($anchorDate->addDays(29));
        expect($service->getBookPromotionBlock($romanceFreeBook)['status'])->toBe('cooldown');
        expect(fn () => $service->assertEligibleForCheckout($romanceFreeBook, $catalog['plans']['pillowtalkbooks'], $anchorDate->addDays(30)))
            ->toThrow(ValidationException::class);

        // Day +30 -> cooldown complete, book is eligible again
        CarbonImmutable::setTestNow($anchorDate->addDays(30));
        expect($service->getBookPromotionBlock($romanceFreeBook))->toBeNull();
        $service->assertEligibleForCheckout($romanceFreeBook, $catalog['plans']['pillowtalkbooks'], $anchorDate->addDays(30));
    } finally {
        CarbonImmutable::setTestNow();
    }

    // Option B: failed and unpaid pending orders do NOT block dates or appear in blocked windows
    $thirdBook = Book::create([
        'user_id' => $author->id,
        'genre_id' => $catalog['genres']['romance']->id,
        'title' => 'Unpaid Pending Book',
        'description' => 'Has only pending and failed orders.',
        'price' => '9.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $thirdBook->id,
        'plan_id' => $catalog['plans']['pillowtalkbooks']->id,
        'promotion_date' => $today->addDays(5),
        'promotion_ends_at' => $today->addDays(6),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_elig_pend_'.uniqid('', true),
        'expires_at' => now()->addMinutes(20),
    ]);

    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $thirdBook->id,
        'plan_id' => $catalog['plans']['pillowtalkbooks']->id,
        'promotion_date' => $today->addDays(6),
        'promotion_ends_at' => $today->addDays(7),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_FAILED,
        'stripe_payment_intent_id' => 'pi_elig_fail_'.uniqid('', true),
    ]);

    expect($service->getBlockedWindowsForBook($thirdBook))->toBe([]);
    $service->assertEligibleForCheckout($thirdBook, $catalog['plans']['pillowtalkbooks'], $today->addDays(5));

    // Other books remain unaffected by $paidOrder on $childrensBook
    $otherBook = Book::create([
        'user_id' => $author->id,
        'genre_id' => $catalog['genres']['childrens']->id,
        'title' => 'Another Childrens Book',
        'description' => 'Separate book with no orders.',
        'price' => '5.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $service->assertEligibleForCheckout(
        $otherBook,
        $catalog['plans']['momma-says-read'],
        $anchorTuesday->previous(CarbonImmutable::MONDAY)
    );
});

test('assertBookUpdateAllowed and getBookEditLock protect booked promotion invariants', function () {
    $catalog = seedEligibilityCatalog();
    $author = createEligibilityTestAuthor('edit-lock');
    $service = app(PromotionEligibilityService::class);
    $today = $service->serverToday();

    $romanceBook = Book::create([
        'user_id' => $author->id,
        'genre_id' => $catalog['genres']['romance']->id,
        'title' => 'Locked Romance',
        'description' => 'Booked on Pillowtalkbooks.',
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    // 1. Active/upcoming paid order for Pillowtalkbooks
    $paidOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $romanceBook->id,
        'plan_id' => $catalog['plans']['pillowtalkbooks']->id,
        'promotion_date' => $today->addDays(2),
        'promotion_ends_at' => $today->addDays(3),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_PAID,
        'stripe_payment_intent_id' => 'pi_lock_paid_'.uniqid('', true),
        'paid_at' => now(),
    ]);

    $lock = $service->getBookEditLock($romanceBook);
    expect($lock)->not->toBeNull()
        ->and($lock['locked_fields'])->toContain('status', 'genre_id')
        ->and($lock['locked_fields'])->not->toContain('price')
        ->and($lock['orders'])->toHaveCount(1);

    // Blocks switching to draft
    try {
        $service->assertBookUpdateAllowed($romanceBook, ['status' => Book::STATUS_DRAFT]);
        expect()->fail('Expected ValidationException for status=draft');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('status');
    }

    // Blocks changing genre_id away from Romance
    try {
        $service->assertBookUpdateAllowed($romanceBook, ['genre_id' => $catalog['genres']['horror']->id]);
        expect()->fail('Expected ValidationException for genre_id');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('genre_id');
    }

    // Allows editing unrelated fields + keeping genre_id & published status + changing price (Pillowtalkbooks does not require free)
    $service->assertBookUpdateAllowed($romanceBook, [
        'title' => 'New Title',
        'description' => 'Updated description stays allowed.',
        'genre_id' => $catalog['genres']['romance']->id,
        'price' => '7.99',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    // 2. Live pending order for Perma Free locks price at $0.00 (and allows genre change since all_genres=true)
    $freeBook = Book::create([
        'user_id' => $author->id,
        'genre_id' => $catalog['genres']['fantasy']->id,
        'title' => 'Locked Free Book',
        'description' => 'Live pending Perma Free order.',
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    $pendingOrder = PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $freeBook->id,
        'plan_id' => $catalog['plans']['perma-free']->id,
        'promotion_date' => $today->next(CarbonImmutable::TUESDAY),
        'promotion_ends_at' => $today->next(CarbonImmutable::TUESDAY)->addDay(),
        'amount' => '15.00',
        'status' => PromotionOrder::STATUS_PENDING,
        'stripe_payment_intent_id' => 'pi_lock_pend_'.uniqid('', true),
        'expires_at' => now()->addMinutes(25),
    ]);

    $freeLock = $service->getBookEditLock($freeBook);
    expect($freeLock)->not->toBeNull()
        ->and($freeLock['locked_fields'])->toContain('status', 'price')
        ->and($freeLock['locked_fields'])->not->toContain('genre_id');

    try {
        $service->assertBookUpdateAllowed($freeBook, ['price' => '0.01']);
        expect()->fail('Expected ValidationException for price > 0.00');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('price');
    }

    // Changing genre_id is allowed under all_genres=true when keeping price 0.00
    $service->assertBookUpdateAllowed($freeBook, [
        'genre_id' => $catalog['genres']['romance']->id,
        'price' => '0.00',
        'status' => Book::STATUS_PUBLISHED,
    ]);

    // 3. Expired pending order does NOT lock
    $pendingOrder->update(['expires_at' => now()->subMinute()]);
    expect($service->getBookEditLock($freeBook))->toBeNull();
    $service->assertBookUpdateAllowed($freeBook, [
        'price' => '9.99',
        'status' => Book::STATUS_DRAFT,
    ]);

    // 4. Ended paid order (promotion_ends_at <= serverToday) or failed order does NOT lock
    $paidOrder->update([
        'promotion_date' => $today->subDay(),
        'promotion_ends_at' => $today,
    ]);
    expect($service->getBookEditLock($romanceBook))->toBeNull();
    $service->assertBookUpdateAllowed($romanceBook, [
        'genre_id' => $catalog['genres']['horror']->id,
        'status' => Book::STATUS_DRAFT,
    ]);

    PromotionOrder::create([
        'user_id' => $author->id,
        'book_id' => $romanceBook->id,
        'plan_id' => $catalog['plans']['pillowtalkbooks']->id,
        'promotion_date' => $today->addDays(4),
        'promotion_ends_at' => $today->addDays(5),
        'amount' => '19.00',
        'status' => PromotionOrder::STATUS_FAILED,
        'stripe_payment_intent_id' => 'pi_lock_fail_'.uniqid('', true),
    ]);
    expect($service->getBookEditLock($romanceBook))->toBeNull();
});
