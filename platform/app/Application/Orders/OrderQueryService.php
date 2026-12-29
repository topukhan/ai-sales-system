<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Orders\Models\Order;

final class OrderQueryService
{
    /** @return array<string, mixed> */
    public function listOrders(int $tenantId, int $shopId, ?string $status = null, int $perPage = 20): array
    {
        $perPage = max(1, min(50, $perPage));

        $query = Order::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->with(['items', 'paymentSubmissions']);

        if ($status !== null && in_array(strtolower(trim($status)), ['pending', 'confirmed', 'cancelled'], true)) {
            $query->where('status', strtolower(trim($status)));
        }

        // What waits for a person comes first.
        $paginator = $query->orderByRaw("status = 'pending' DESC")->orderByDesc('id')->paginate($perPage);

        return [
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    public function getOrder(int $tenantId, int $shopId, int $orderId): Order
    {
        return Order::query()
            ->where('id', $orderId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->with(['items', 'paymentSubmissions'])
            ->firstOrFail();
    }
}
