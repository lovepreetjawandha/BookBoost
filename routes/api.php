<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminGenreController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AuthorBookController;
use App\Http\Controllers\Api\AuthorPromotionController;
use App\Http\Controllers\Api\CoverController;
use App\Http\Controllers\Api\PublicBookController;
use App\Http\Controllers\Api\PublicContactController;
use App\Http\Controllers\Api\PublicNewsletterController;
use App\Http\Controllers\Api\StripeWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->group(function (): void {
    Route::get('/books', [PublicBookController::class, 'index']);
    Route::get('/books/{book}', [PublicBookController::class, 'show']);
    Route::get('/covers/{book}', CoverController::class);

    Route::middleware('throttle:public-forms')->group(function (): void {
        Route::post('/newsletter', PublicNewsletterController::class);
        Route::post('/contact', PublicContactController::class);
    });
});

Route::prefix('auth')->group(function (): void {
    Route::middleware('throttle:auth')->group(function (): void {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
    });

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
    });
});

Route::middleware(['auth:sanctum', 'role:author'])->prefix('author')->group(function (): void {
    Route::get('/genres', [AuthorBookController::class, 'genres']);
    Route::get('/books', [AuthorBookController::class, 'index']);
    Route::post('/books', [AuthorBookController::class, 'store']);
    Route::get('/books/{book}', [AuthorBookController::class, 'show']);
    Route::put('/books/{book}', [AuthorBookController::class, 'update']);
    Route::delete('/books/{book}', [AuthorBookController::class, 'destroy']);

    Route::get('/promotions', [AuthorPromotionController::class, 'plans']);
    Route::get('/my-promotions', [AuthorPromotionController::class, 'myPromotions']);

    Route::middleware('throttle:checkout')->group(function (): void {
        Route::get('/books/{book}/promotion-eligibility', [AuthorPromotionController::class, 'eligibility']);
        Route::post('/checkout', [AuthorPromotionController::class, 'checkout']);
        Route::post('/orders/{order}/confirm', [AuthorPromotionController::class, 'confirm']);
        Route::post('/orders/{order}/cancel', [AuthorPromotionController::class, 'cancel']);
    });
});

Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(function (): void {
    Route::get('/authors', [AdminController::class, 'authors']);
    Route::get('/orders', [AdminController::class, 'orders']);
    Route::get('/inquiries', [AdminController::class, 'inquiries']);
    Route::post('/inquiries/{inquiry}/reply', [AdminController::class, 'reply']);
    Route::get('/subscribers', [AdminController::class, 'subscribers']);
    Route::get('/genres', [AdminGenreController::class, 'index']);
    Route::post('/genres', [AdminGenreController::class, 'store']);
    Route::patch('/genres/{genre}', [AdminGenreController::class, 'update']);
    Route::delete('/genres/{genre}', [AdminGenreController::class, 'destroy']);
});

Route::post('/webhooks/stripe', StripeWebhookController::class);
