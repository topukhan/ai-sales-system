<?php

declare(strict_types=1);

use App\Http\Controllers\M2\InboxController;
use App\Http\Controllers\M2\OrderController;
use App\Http\Controllers\M2\ProductSourceController;
use App\Http\Controllers\M2\ShopAccessController;
use App\Http\Controllers\M2\ShopOperationsController;
use App\Http\Controllers\M2\TeamMembershipController;
use App\Http\Controllers\M2\TenantController;
use App\Http\Controllers\M2\WebhookIngestionController;
use App\Http\Middleware\M2\ResolveShopContext;
use App\Http\Middleware\M2\ResolveTenantContext;
use App\Http\Middleware\M2\VerifyMerchantWebhookSignature;
use App\Http\Middleware\M2\VerifyMetaWebhookSignature;
use Illuminate\Support\Facades\Route;

Route::prefix('m2/webhooks')->middleware('throttle:messenger-webhook')->group(function (): void {
    Route::get('/messenger', [WebhookIngestionController::class, 'verifyMessenger']);
    Route::post('/messenger', [WebhookIngestionController::class, 'ingestMessenger'])
        ->middleware(VerifyMetaWebhookSignature::class.':messenger');

    Route::get('/whatsapp', [WebhookIngestionController::class, 'verifyWhatsApp']);
    Route::post('/whatsapp', [WebhookIngestionController::class, 'ingestWhatsApp'])
        ->middleware(VerifyMetaWebhookSignature::class.':whatsapp');

    Route::post('/merchant/{productSource}', [WebhookIngestionController::class, 'ingestMerchantSync'])
        ->middleware(VerifyMerchantWebhookSignature::class);
});

Route::middleware('auth')->prefix('m2')->group(function (): void {
    Route::post('/tenant/switch', [TenantController::class, 'switchTenant']);

    Route::middleware(ResolveTenantContext::class)->group(function (): void {
        Route::delete('/tenant', [TenantController::class, 'destroyTenant']);
        Route::get('/audit-logs', [TenantController::class, 'auditLogs']);

        Route::get('/memberships', [TeamMembershipController::class, 'index']);
        Route::post('/memberships', [TeamMembershipController::class, 'store']);
        Route::patch('/memberships/{membership}', [TeamMembershipController::class, 'update']);
        Route::delete('/memberships/{membership}', [TeamMembershipController::class, 'destroy']);

        Route::post('/shops', [ShopAccessController::class, 'storeShop']);

        Route::middleware(ResolveShopContext::class)->prefix('shops/{shop}')->group(function (): void {
            Route::get('/', [ShopAccessController::class, 'showShop']);
            Route::patch('/', [ShopAccessController::class, 'updateShop']);
            Route::put('/secrets', [ShopAccessController::class, 'updateSecret']);
            Route::post('/channels', [ShopAccessController::class, 'storeChannel']);
            Route::post('/product-sources', [ShopAccessController::class, 'storeProductSource']);
            Route::put('/product-sources/{source}', [ProductSourceController::class, 'updateSource']);
            Route::post('/product-sources/{source}/pull', [ProductSourceController::class, 'pull']);
            Route::post('/product-sources/{source}/sync', [ProductSourceController::class, 'syncItem']);
            Route::put('/policy', [ShopAccessController::class, 'updatePolicy']);
            Route::get('/products', [ShopAccessController::class, 'indexProducts']);
            Route::post('/products', [ShopAccessController::class, 'storeProduct']);
            Route::patch('/products/{product}/availability', [ProductSourceController::class, 'updateManualAvailability']);
            Route::get('/catalog/{product}', [ProductSourceController::class, 'showAuthoritativeProduct']);

            Route::get('/inbox', [InboxController::class, 'page']);
            Route::get('/inbox/conversations', [InboxController::class, 'index']);
            Route::get('/inbox/conversations/{conversation}', [InboxController::class, 'show']);
            Route::patch('/inbox/conversations/{conversation}/assign', [InboxController::class, 'assign']);
            Route::patch('/inbox/conversations/{conversation}/status', [InboxController::class, 'updateStatus']);
            Route::post('/inbox/conversations/{conversation}/replies', [InboxController::class, 'reply']);

            Route::get('/conversations/{conversation}', [ShopOperationsController::class, 'showConversation']);

            Route::get('/orders', [OrderController::class, 'index']);
            Route::post('/orders', [OrderController::class, 'store']);
            Route::get('/orders/{order}', [OrderController::class, 'show']);
            Route::post('/orders/{order}/confirm', [OrderController::class, 'confirm']);
            Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
            Route::post('/orders/{order}/payments', [OrderController::class, 'submitPaymentProof']);
            Route::post('/orders/{order}/payments/{submission}/verify', [OrderController::class, 'verifyPayment']);
            Route::delete('/orders/{order}', [OrderController::class, 'destroy']);
        });
    });
});
