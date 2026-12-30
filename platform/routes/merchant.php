<?php

declare(strict_types=1);

use App\Http\Controllers\ChatWidget\ChatMessagesController;
use App\Http\Controllers\ChatWidget\ChatWidgetController;
use App\Http\Controllers\Merchant\CatalogImportController;
use App\Http\Controllers\Merchant\ChannelController;
use App\Http\Controllers\Merchant\ChatOrderController;
use App\Http\Controllers\Merchant\DeliveryZoneController;
use App\Http\Controllers\Merchant\HomeController;
use App\Http\Controllers\Merchant\InboxController;
use App\Http\Controllers\Merchant\InboxQuestionController;
use App\Http\Controllers\Merchant\InvitationAcceptController;
use App\Http\Controllers\Merchant\OrderController;
use App\Http\Controllers\Merchant\PaymentClaimController;
use App\Http\Controllers\Merchant\ProductController;
use App\Http\Controllers\Merchant\ProductSourceController;
use App\Http\Controllers\Merchant\RegisterController;
use App\Http\Controllers\Merchant\ShopAccessController;
use App\Http\Controllers\Merchant\ShopOperationsController;
use App\Http\Controllers\Merchant\ShopSetupController;
use App\Http\Controllers\Merchant\TeamInvitationController;
use App\Http\Controllers\Merchant\TeamMembershipController;
use App\Http\Controllers\Merchant\TenantController;
use App\Http\Controllers\Merchant\TenantCreationController;
use App\Http\Controllers\Merchant\WebhookIngestionController;
use App\Http\Middleware\Tenancy\ResolveShopContext;
use App\Http\Middleware\Tenancy\ResolveTenantContext;
use App\Http\Middleware\Webhooks\ThrottleWebhooks;
use App\Http\Middleware\Webhooks\VerifyMerchantWebhookSignature;
use App\Http\Middleware\Webhooks\VerifyMetaWebhookSignature;
use App\Http\Middleware\Widget\ResolveWidget;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:auth-register');
});

Route::get('/', HomeController::class)->middleware('auth');

// Outside /merchant: the visitor may be signed out and belongs to no tenant yet.
Route::get('/invitation', [InvitationAcceptController::class, 'show']);
Route::post('/invitation', [InvitationAcceptController::class, 'open'])->middleware('throttle:invitation-accept');
Route::post('/invitation/accept', [InvitationAcceptController::class, 'accept'])->middleware(['auth', 'throttle:invitation-accept']);

// No session, no cookies: nobody is signed in, and a webhook must not depend on where sessions are kept.
Route::prefix('webhooks')->withoutMiddleware('web')->middleware(ThrottleWebhooks::class.':messenger-webhook')->group(function (): void {
    Route::get('/messenger', [WebhookIngestionController::class, 'verifyMessenger']);
    Route::post('/messenger', [WebhookIngestionController::class, 'ingestMessenger'])
        ->middleware(VerifyMetaWebhookSignature::class.':messenger');

    Route::post('/merchant/{productSource}', [WebhookIngestionController::class, 'ingestMerchantSync'])
        ->middleware(VerifyMerchantWebhookSignature::class);
});

// WhatsApp is limited apart from the others: its many reports must not use up their minute.
Route::prefix('webhooks')->withoutMiddleware('web')->middleware(ThrottleWebhooks::class.':whatsapp-webhook')->group(function (): void {
    Route::get('/whatsapp', [WebhookIngestionController::class, 'verifyWhatsApp']);
    Route::post('/whatsapp', [WebhookIngestionController::class, 'ingestWhatsApp'])
        ->middleware(VerifyMetaWebhookSignature::class.':whatsapp');
});

// The chat box on a shop's own website. No session, no cookies: the listed address and the visitor's token count.
Route::prefix('widget/{publicId}')->withoutMiddleware('web')->group(function (): void {
    Route::post('/sessions', [ChatWidgetController::class, 'start'])->middleware([ResolveWidget::class, 'throttle:chat-widget-sessions']);
    Route::post('/messages', [ChatMessagesController::class, 'send'])->middleware('chat-visitor-send');
    Route::get('/messages', [ChatMessagesController::class, 'index'])->middleware('chat-visitor-read');
    Route::post('/seen', [ChatMessagesController::class, 'seen'])->middleware('chat-visitor-read');
    Route::options('/{path}', [ChatWidgetController::class, 'preflight'])->where('path', '.*')
        ->middleware([ResolveWidget::class, 'throttle:chat-widget-preflight']);
});

Route::middleware('auth')->prefix('merchant')->group(function (): void {
    Route::post('/tenants', [TenantCreationController::class, 'store'])->middleware('throttle:tenant-create');
    Route::post('/tenant/switch', [TenantController::class, 'switchTenant']);

    Route::middleware(ResolveTenantContext::class)->group(function (): void {
        Route::delete('/tenant', [TenantController::class, 'destroyTenant']);
        Route::get('/audit-logs', [TenantController::class, 'auditLogs']);

        Route::get('/memberships', [TeamMembershipController::class, 'index']);
        Route::patch('/memberships/{membership}', [TeamMembershipController::class, 'update']);
        Route::delete('/memberships/{membership}', [TeamMembershipController::class, 'destroy']);

        Route::get('/invitations', [TeamInvitationController::class, 'index']);
        Route::post('/invitations', [TeamInvitationController::class, 'store'])->middleware('throttle:invitation-create');
        Route::delete('/invitations/{invitation}', [TeamInvitationController::class, 'destroy']);

        Route::post('/shops', [ShopAccessController::class, 'storeShop']);

        Route::middleware(ResolveShopContext::class)->prefix('shops/{shop}')->group(function (): void {
            Route::get('/', [ShopAccessController::class, 'showShop']);
            Route::patch('/', [ShopAccessController::class, 'updateShop']);
            Route::get('/setup', [ShopSetupController::class, 'show']);
            Route::put('/secrets', [ShopSetupController::class, 'updateAiKey']);
            Route::post('/channels', [ChannelController::class, 'store']);
            Route::patch('/channels/{channel}', [ChannelController::class, 'update']);
            Route::post('/delivery-zones', [DeliveryZoneController::class, 'store']);
            Route::patch('/delivery-zones/{zone}', [DeliveryZoneController::class, 'update']);
            Route::delete('/delivery-zones/{zone}', [DeliveryZoneController::class, 'destroy']);
            Route::post('/product-sources', [ProductSourceController::class, 'store']);
            Route::put('/product-sources/{source}', [ProductSourceController::class, 'updateSource']);
            Route::post('/product-sources/{source}/pull', [ProductSourceController::class, 'pull']);
            Route::post('/product-sources/{source}/sync', [ProductSourceController::class, 'syncItem']);
            Route::put('/policy', [ShopSetupController::class, 'updatePolicy']);
            Route::get('/catalog', [ProductController::class, 'page']);
            Route::get('/products', [ProductController::class, 'index']);
            Route::post('/products', [ProductController::class, 'store']);
            Route::patch('/products/{product}', [ProductController::class, 'update'])->whereNumber('product');
            Route::post('/imports', [CatalogImportController::class, 'store']);
            Route::put('/imports/{import}/columns', [CatalogImportController::class, 'columns'])->whereNumber('import');
            Route::post('/imports/{import}/save', [CatalogImportController::class, 'save'])->whereNumber('import');
            Route::patch('/products/{product}/availability', [ProductSourceController::class, 'updateManualAvailability']);
            Route::get('/catalog/{product}', [ProductSourceController::class, 'showAuthoritativeProduct']);

            Route::get('/inbox', [InboxController::class, 'page']);
            Route::get('/inbox/conversations', [InboxController::class, 'index']);
            Route::get('/inbox/conversations/{conversation}', [InboxController::class, 'show']);
            Route::patch('/inbox/conversations/{conversation}/assign', [InboxController::class, 'assign']);
            Route::patch('/inbox/conversations/{conversation}/status', [InboxController::class, 'updateStatus']);
            Route::post('/inbox/conversations/{conversation}/replies', [InboxController::class, 'reply']);
            Route::post('/inbox/conversations/{conversation}/questions/{question}/answer', [InboxQuestionController::class, 'answer'])
                ->whereNumber(['conversation', 'question']);
            Route::post('/inbox/conversations/{conversation}/retry', [InboxQuestionController::class, 'retry'])->whereNumber('conversation');

            Route::get('/conversations/{conversation}', [ShopOperationsController::class, 'showConversation']);

            Route::get('/inbox/conversations/{conversation}/order-draft', [ChatOrderController::class, 'show'])->whereNumber('conversation');
            Route::put('/inbox/conversations/{conversation}/order-draft', [ChatOrderController::class, 'saveDraft'])->whereNumber('conversation');
            Route::post('/inbox/conversations/{conversation}/order-quotes', [ChatOrderController::class, 'quoteDraft'])->whereNumber('conversation');
            Route::post('/inbox/conversations/{conversation}/orders', [ChatOrderController::class, 'order'])->whereNumber('conversation');

            Route::get('/claims', [PaymentClaimController::class, 'index']);
            Route::post('/claims', [PaymentClaimController::class, 'store']);
            Route::post('/claims/{claim}/order', [PaymentClaimController::class, 'link'])->whereNumber('claim');
            Route::post('/claims/{claim}/remove', [PaymentClaimController::class, 'remove'])->whereNumber('claim');
            Route::get('/claims/{claim}/picture', [PaymentClaimController::class, 'picture'])->whereNumber('claim');

            Route::get('/order-list', [OrderController::class, 'page']);
            Route::get('/orders', [OrderController::class, 'index']);
            Route::get('/orders/{order}', [OrderController::class, 'show']);
            Route::post('/orders/{order}/confirm', [OrderController::class, 'confirm']);
            Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
            Route::post('/orders/{order}/charges', [OrderController::class, 'setCharges']);
            Route::post('/orders/{order}/payments', [OrderController::class, 'submitPaymentProof']);
            Route::post('/orders/{order}/payments/{submission}/verify', [OrderController::class, 'verifyPayment']);
            Route::delete('/orders/{order}', [OrderController::class, 'destroy']);
        });
    });
});
