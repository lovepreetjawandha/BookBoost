<?php

use App\Http\Controllers\Api\AdminCampaignController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminGenreController;
use App\Http\Controllers\Api\AdminNotificationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AuthorBookController;
use App\Http\Controllers\Api\AuthorPromotionController;
use App\Http\Controllers\Api\CoverController;
use App\Http\Controllers\Api\PublicBookController;
use App\Http\Controllers\Api\PublicCampaignTrackingController;
use App\Http\Controllers\Api\PublicContactController;
use App\Http\Controllers\Api\PublicNewsletterController;
use App\Http\Controllers\Api\PublicUnsubscribeController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\Webhooks\BrevoWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->group(function (): void {
    Route::get('/books', [PublicBookController::class, 'index']);
    Route::get('/books/{book}', [PublicBookController::class, 'show']);
    Route::get('/covers/{book}', CoverController::class);
    Route::get('/campaigns/track/open/{deliveryToken}', [PublicCampaignTrackingController::class, 'open']);
    Route::get('/campaigns/track/click/{deliveryToken}', [PublicCampaignTrackingController::class, 'click']);
    Route::get('/newsletter/unsubscribe/{token}', [PublicUnsubscribeController::class, 'show']);

    Route::middleware('throttle:public-forms')->group(function (): void {
        Route::post('/newsletter', PublicNewsletterController::class);
        Route::post('/newsletter/unsubscribe/{token}', [PublicUnsubscribeController::class, 'store']);
        Route::post('/campaigns/track/proceed', [PublicCampaignTrackingController::class, 'proceed']);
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

    Route::get('/campaigns/analytics', [AdminCampaignController::class, 'analytics']);
    Route::post('/campaigns/run', [AdminCampaignController::class, 'run']);
    Route::get('/campaigns/export/summary', [AdminCampaignController::class, 'exportSummary']);
    Route::get('/campaigns', [AdminCampaignController::class, 'index']);
    Route::get('/campaigns/{campaign}/deliveries', [AdminCampaignController::class, 'deliveries']);
    Route::post('/campaigns/{campaign}/retry-failed', [AdminCampaignController::class, 'retryFailed']);
    Route::get('/campaigns/{campaign}/export/deliveries', [AdminCampaignController::class, 'exportDeliveries']);

    Route::get('/notifications', [AdminNotificationController::class, 'index']);
    Route::post('/notifications/{notification}/read', [AdminNotificationController::class, 'markRead']);
});

Route::post('/webhooks/stripe', StripeWebhookController::class);
Route::post('/webhooks/brevo', BrevoWebhookController::class);
