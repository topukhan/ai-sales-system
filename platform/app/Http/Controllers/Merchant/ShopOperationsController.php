<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class ShopOperationsController extends Controller
{
    public function __construct(private readonly ContextStore $contextStore) {}

    public function showConversation(int $shop, int $conversation): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageInbox->value, [$shopContext->shopId]);

        $record = Conversation::query()
            ->where('id', $conversation)
            ->where('tenant_id', $shopContext->tenantId)
            ->where('shop_id', $shopContext->shopId)
            ->firstOrFail();

        return response()->json($record);
    }

    public function showOrder(int $shop, int $order): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageOrders->value, [$shopContext->shopId]);

        $record = Order::query()
            ->where('id', $order)
            ->where('tenant_id', $shopContext->tenantId)
            ->where('shop_id', $shopContext->shopId)
            ->firstOrFail();

        return response()->json($record);
    }

    public function verifyPayment(int $shop, int $order, int $submission): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::VerifyPayment->value, [$shopContext->shopId]);

        $record = OrderPaymentSubmission::query()
            ->where('id', $submission)
            ->where('order_id', $order)
            ->where('tenant_id', $shopContext->tenantId)
            ->where('shop_id', $shopContext->shopId)
            ->firstOrFail();

        return response()->json(['id' => $record->id, 'authorized' => true]);
    }

    public function deleteOrder(): JsonResponse
    {
        // P07: orders are never deleted (405 Method Not Allowed for every role).
        abort(405, 'Orders cannot be deleted; cancel only.');
    }
}
