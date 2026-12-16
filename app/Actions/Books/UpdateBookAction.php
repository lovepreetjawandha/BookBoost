<?php

namespace App\Actions\Books;

use App\Models\Book;
use App\Services\PromotionEligibilityService;
use Illuminate\Support\Facades\DB;

/**
 * Updates an author's book inside a locked transaction while enforcing active promotion edit locks.
 */
class UpdateBookAction
{
    public function __construct(private readonly PromotionEligibilityService $eligibilityService) {}

    /**
     * Lock the book row, verify edit locks, and persist validated updates atomically.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function execute(Book $book, array $attributes): Book
    {
        return DB::transaction(function () use ($book, $attributes): Book {
            $lockedBook = Book::query()
                ->whereKey($book->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->eligibilityService->assertBookUpdateAllowed($lockedBook, $attributes);

            $lockedBook->update($attributes);

            return $lockedBook;
        });
    }
}
