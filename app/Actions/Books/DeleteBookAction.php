<?php

namespace App\Actions\Books;

use App\Models\Book;
use App\Models\PromotionOrder;
use App\Services\PublicCatalogCache;

/**
 * Deletes an author's book unless it has paid promotion orders, cleaning up cover storage and catalog cache.
 */
class DeleteBookAction
{
    public function __construct(private readonly StoreCoverImageAction $storeCoverImage) {}

    /**
     * Execute book deletion with paid-promotion guard, cover cleanup, and cache invalidation.
     */
    public function execute(Book $book): void
    {
        if ($book->promotionOrders()->where('status', PromotionOrder::STATUS_PAID)->exists()) {
            abort(409, 'Cannot delete a book with paid promotion orders.');
        }

        $coverPath = $book->cover_image;
        $book->delete();

        $this->storeCoverImage->delete($coverPath);
        PublicCatalogCache::forgetCatalog();
    }
}
