<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Audit\AuditedTransaction;
use App\Application\Catalog\AuthoritativeCatalogQueryService;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Enums\AvailabilityStatus;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Services\OrderAmounts;
use App\Domain\Orders\Services\PhoneNormalizer;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class OrderService
{
    public function __construct(
        private readonly AuthoritativeCatalogQueryService $catalogQuery,
        private readonly OrderAmounts $orderAmounts,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly AuditedTransaction $transaction,
    ) {}

    /** @param array<string, mixed> $input */
    public function createOrder(int $tenantId, int $shopId, int $conversationId, array $input, ?int $actorUserId = null): Order
    {
        $conversation = Conversation::query()
            ->where('id', $conversationId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->firstOrFail();

        $idempotencyKey = trim((string) ($input['idempotency_key'] ?? ''));
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new OrderDomainException('idempotency_key is required.', 422);
        }

        $existing = $this->findByIdempotencyKey($tenantId, $shopId, $conversationId, $idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        $normalizedPhone = $this->phoneNormalizer->normalize((string) ($input['phone'] ?? ''));
        $customerName = trim((string) ($input['customer_name'] ?? ''));
        $deliveryAddress = trim((string) ($input['delivery_address'] ?? ''));
        $paymentMethod = strtolower(trim((string) ($input['payment_method'] ?? 'cod')));

        if ($customerName === '' || $deliveryAddress === '') {
            throw new OrderDomainException('customer_name and delivery_address are required.', 422);
        }

        $validatedLines = $this->validateAuthoritativeItems($tenantId, $shopId, (array) ($input['items'] ?? []));
        $zone = $this->resolveDeliveryZone($tenantId, $shopId, $input['delivery_zone_id'] ?? null);
        $policy = ShopPolicy::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->first();
        $totals = $this->orderAmounts->calculate($validatedLines, $policy, $zone, $paymentMethod);

        // P05: duplicate phone in same tenant sets warning flag & audits, NEVER rejects or auto-merges ChannelIdentity.
        $duplicateWarning = Customer::query()->where('tenant_id', $tenantId)->where('normalized_phone', $normalizedPhone)->exists()
            || Order::query()->where('tenant_id', $tenantId)->where('normalized_phone', $normalizedPhone)->exists();

        try {
            return DB::transaction(function () use (
                $tenantId, $shopId, $conversation, $idempotencyKey, $normalizedPhone,
                $customerName, $deliveryAddress, $paymentMethod, $zone, $validatedLines,
                $totals, $duplicateWarning, $actorUserId
            ): Order {
                $customerId = $conversation->customer_id;
                if ($customerId === null) {
                    $customer = Customer::query()->create([
                        'tenant_id' => $tenantId,
                        'normalized_phone' => $normalizedPhone,
                        'display_name' => $customerName,
                    ]);
                    $customerId = (int) $customer->id;
                }

                $order = Order::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'conversation_id' => $conversation->id,
                    'customer_id' => $customerId,
                    'idempotency_key' => $idempotencyKey,
                    'status' => OrderStatus::Pending->value,
                    'payment_status' => $totals['payment_status'],
                    'subtotal' => $totals['subtotal'],
                    'discount' => $totals['discount'],
                    'delivery_charge' => $totals['delivery_charge'],
                    'cod_fee' => $totals['cod_fee'],
                    'grand_total' => $totals['grand_total'],
                    'advance_paid' => $totals['advance_paid'],
                    'due_amount' => $totals['due_amount'],
                    'cod_collectible' => $totals['cod_collectible'],
                    'delivery_zone_name' => $zone?->name,
                    'payment_method' => $paymentMethod,
                    'customer_name' => $customerName,
                    'normalized_phone' => $normalizedPhone,
                    'delivery_address' => $deliveryAddress,
                    'duplicate_phone_warning' => $duplicateWarning,
                ]);

                foreach ($validatedLines as $line) {
                    OrderItem::query()->create([
                        'tenant_id' => $tenantId,
                        'order_id' => $order->id,
                        'product_id' => $line['product_id'],
                        'product_name_snapshot' => $line['name'],
                        'unit_price' => $line['unit_price'],
                        'quantity' => $line['quantity'],
                        'line_total' => bcmul($line['unit_price'], (string) $line['quantity'], 2),
                    ]);
                }

                $this->audit($order, $actorUserId, 'order.created', [
                    'grand_total' => $totals['grand_total'],
                    'payment_status' => $totals['payment_status'],
                    'duplicate_phone_warning' => $duplicateWarning,
                ]);

                if ($duplicateWarning) {
                    $this->audit($order, $actorUserId, 'order.duplicate_phone_warning', [
                        'conversation_id' => (int) $conversation->id,
                    ]);
                }

                return $order->fresh(['items', 'paymentSubmissions']);
            });
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                $existingAfterRace = $this->findByIdempotencyKey($tenantId, $shopId, $conversationId, $idempotencyKey);
                if ($existingAfterRace !== null) {
                    return $existingAfterRace;
                }
            }
            throw $e;
        }
    }

    public function confirmOrder(int $tenantId, int $shopId, int $orderId, int $actorUserId): Order
    {
        return $this->transaction->run(function () use ($tenantId, $shopId, $orderId, $actorUserId): Order {
            $order = $this->lockOrder($tenantId, $shopId, $orderId);

            if ($order->status !== OrderStatus::Pending->value) {
                $this->reject($order, $actorUserId, 'invalid_confirm_state', "Cannot confirm order in [{$order->status}] status.");
            }

            if ($order->grand_total === null) {
                $this->reject($order, $actorUserId, 'amounts_not_set', 'The total of this order is not set, so it cannot be confirmed.');
            }

            // P04: unverified or pending payment MUST block confirmation.
            if (in_array($order->payment_status, [PaymentStatus::AwaitingPayment->value, PaymentStatus::ProofSubmitted->value], true)) {
                $this->reject($order, $actorUserId, 'payment_not_verified', 'Payment must be verified by Owner or Admin before confirming order.');
            }

            $order->update([
                'status' => OrderStatus::Confirmed->value,
                'customer_confirmed_at' => $order->customer_confirmed_at ?? now(),
            ]);

            $this->audit($order, $actorUserId, 'order.confirmed', [
                'grand_total' => (string) $order->grand_total,
                'payment_status' => (string) $order->payment_status,
            ]);

            return $order->fresh(['items', 'paymentSubmissions']);
        });
    }

    /**
     * @param  array<int, mixed>  $rawItems
     * @return list<array{product_id: int, name: string, unit_price: string, quantity: int}>
     */
    private function validateAuthoritativeItems(int $tenantId, int $shopId, array $rawItems): array
    {
        if ($rawItems === []) {
            throw new OrderDomainException('Order must contain at least one item.', 422);
        }

        $lines = [];
        foreach ($rawItems as $entry) {
            if (! is_array($entry)) {
                throw new OrderDomainException('Invalid order item.', 422);
            }
            $productId = isset($entry['product_id']) && is_numeric($entry['product_id']) ? (int) $entry['product_id'] : 0;
            $qty = isset($entry['quantity']) && is_numeric($entry['quantity']) ? (int) $entry['quantity'] : 0;
            if ($productId <= 0 || $qty <= 0) {
                throw new OrderDomainException('Each order item requires valid product_id and positive quantity.', 422);
            }

            try {
                $item = $this->catalogQuery->getAuthoritativeProduct($tenantId, $shopId, $productId);
            } catch (ProductSourceUnavailableException) {
                throw new OrderDomainException('Authoritative merchant catalog unavailable; order cannot be created.', 503);
            }

            if ($item === null) {
                throw new OrderDomainException('Product is unavailable in this shop.', 422);
            }
            if ($item->availabilityStatus === AvailabilityStatus::OutOfStock) {
                throw new OrderDomainException("Product [{$item->name}] is out of stock.", 422);
            }
            if ($item->sourceType === 'count' && $item->stockCount !== null && $item->stockCount < $qty) {
                throw new OrderDomainException("Requested quantity for [{$item->name}] exceeds available stock.", 422);
            }

            $lines[] = [
                'product_id' => $productId,
                'name' => $item->name,
                'unit_price' => $item->price,
                'quantity' => $qty,
            ];
        }

        return $lines;
    }

    private function resolveDeliveryZone(int $tenantId, int $shopId, mixed $zoneId): ?DeliveryZone
    {
        if ($zoneId === null || $zoneId === '') {
            return null;
        }
        if (! is_numeric($zoneId) || (int) $zoneId <= 0) {
            throw new OrderDomainException('Invalid delivery_zone_id.', 422);
        }

        $zone = DeliveryZone::query()
            ->where('id', (int) $zoneId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('is_active', true)
            ->first();

        if ($zone === null) {
            throw new OrderDomainException('Delivery zone is unavailable for this shop.', 422);
        }

        return $zone;
    }

    private function findByIdempotencyKey(int $tenantId, int $shopId, int $conversationId, string $key): ?Order
    {
        return Order::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('conversation_id', $conversationId)
            ->where('idempotency_key', $key)
            ->with(['items', 'paymentSubmissions'])
            ->first();
    }

    private function lockOrder(int $tenantId, int $shopId, int $orderId): Order
    {
        return Order::query()
            ->where('id', $orderId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function reject(Order $order, ?int $actorUserId, string $reason, string $message): never
    {
        throw new OrderDomainException($message, 422, $this->entry($order, $actorUserId, 'order.transition_rejected', ['reason' => $reason]));
    }

    /** @param array<string, mixed> $metadata */
    private function audit(Order $order, ?int $actorUserId, string $event, array $metadata): void
    {
        AuditLog::record($this->entry($order, $actorUserId, $event, $metadata));
    }

    /** @param array<string, mixed> $metadata */
    private function entry(Order $order, ?int $actorUserId, string $event, array $metadata): AuditEntry
    {
        return new AuditEntry(
            tenantId: (int) $order->tenant_id,
            event: $event,
            subjectType: 'order',
            subjectId: (int) $order->id,
            actorUserId: $actorUserId,
            shopId: (int) $order->shop_id,
            metadata: $metadata,
        );
    }
}
