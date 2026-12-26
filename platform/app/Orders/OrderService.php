<?php
namespace App\Orders;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\DeliveryZone;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
/**
 * The one order-creation path for every channel (widget, Messenger,
 * WhatsApp later). Server is price authority: client/AI-supplied prices
 * and amounts are never read. Availability is revalidated against the
 * current catalog, amounts are computed from catalog + merchant pricing
 * config and snapshotted on the order (PRICING_AND_COD.md).
 * Returns [Order $order, bool $duplicate].
 */
class OrderService {
 public function create(Merchant $merchant, Conversation $conversation,
  array $items, string $idempotencyKey, ?int $deliveryZoneId = null,
  ?string $paymentMethod = null, ?string $customerName = null,
  ?string $customerPhone = null, ?string $deliveryAddress = null,
  bool $customerConfirmed = false): array {
  $existing = $this->findExisting($merchant, $conversation, $idempotencyKey);
  if ($existing) { $this->ensureOrderEvent($merchant, $conversation, $existing);
   return [$existing, true]; }
  try {
   $order = DB::transaction(function () use ($merchant, $conversation,
    $items, $idempotencyKey, $deliveryZoneId, $paymentMethod,
    $customerName, $customerPhone, $deliveryAddress, $customerConfirmed) {
    if ($paymentMethod === 'cod' && !$merchant->cod_enabled) {
     throw ValidationException::withMessages(
      ['payment_method' => 'Cash on delivery is not available from this merchant.']);
    }
    $zone = null;
    if ($deliveryZoneId) {
     $zone = DeliveryZone::where('tenant_id', $merchant->id)->find($deliveryZoneId);
     if (!$zone) throw ValidationException::withMessages(
      ['delivery_zone_id' => 'Delivery zone not available from this merchant.']);
    }
    // Aggregate duplicate lines so count-based stock is checked on the
    // total requested quantity, not per line.
    $wanted = [];
    foreach ($items as $item) {
     $wanted[$item['product_id']] =
      ($wanted[$item['product_id']] ?? 0) + $item['quantity'];
    }
    $subtotal = '0.00'; $lines = [];
    foreach ($items as $item) {
     $product = Product::where('tenant_id', $merchant->id)
      ->find($item['product_id']);
     if (!$product || !$product->is_active) throw ValidationException::withMessages(
      ['items' => 'Product not available from this merchant.']);
     if (!$product->isOrderable($wanted[$item['product_id']])) {
      throw ValidationException::withMessages(
       ['items' => "{$product->name} is out of stock."]);
     }
     $line = bcmul((string) $product->price, (string) $item['quantity'], 2);
     $subtotal = bcadd($subtotal, $line, 2);
     $lines[] = ['tenant_id' => $merchant->id, 'product_id' => $product->id,
      'name' => $product->name, 'unit_price' => $product->price,
      'quantity' => $item['quantity'], 'line_total' => $line];
    }
    $discount = '0.00';
    $delivery = $zone ? (string) $zone->charge : (string) $merchant->delivery_charge;
    if ($merchant->free_delivery_threshold !== null
     && bccomp($subtotal, (string) $merchant->free_delivery_threshold, 2) >= 0) {
     $delivery = '0.00';
    }
    $codFee = $paymentMethod === 'cod' ? (string) $merchant->cod_fee : '0.00';
    $grand = bcadd(bcsub($subtotal, $discount, 2), bcadd($delivery, $codFee, 2), 2);
    $advance = '0.00';
    $due = bcsub($grand, $advance, 2);
    $o = Order::create(['tenant_id' => $merchant->id,
     'conversation_id' => $conversation->id, 'status' => 'pending',
     'idempotency_key' => $idempotencyKey,
     'customer_name' => $customerName, 'customer_phone' => $customerPhone,
     'delivery_address' => $deliveryAddress,
     'customer_confirmed_at' => $customerConfirmed ? now() : null,
     'total' => $grand, 'subtotal' => $subtotal, 'discount' => $discount,
     'delivery_charge' => $delivery, 'cod_fee' => $codFee,
     'grand_total' => $grand, 'advance_paid' => $advance,
     'due_amount' => $due, 'delivery_zone_name' => $zone?->name,
     'payment_method' => $paymentMethod]);
    $o->items()->createMany($lines);
    // Order-linked system event for the inbox timeline, in the same
    // transaction as the order (capture passes customerConfirmed=true,
    // so chat orders read order_confirmed; widget proposals that the
    // customer has not confirmed yet read order_created).
    $this->ensureOrderEvent($merchant, $conversation, $o);
    AuditLog::record($merchant->id, 'order.proposed', $o,
     ['total' => $grand, 'subtotal' => $subtotal,
      'delivery_charge' => $delivery, 'cod_fee' => $codFee,
      'payment_method' => $paymentMethod]);
    return $o->load('items');
   });
   return [$order, false];
  } catch (QueryException $e) {
   $existing = $this->findExisting($merchant, $conversation, $idempotencyKey);
   if ($existing) { $this->ensureOrderEvent($merchant, $conversation, $existing);
    return [$existing, true]; }
   throw $e;
  }
 }
 /** Create the order_created/order_confirmed system event if the order
  *  has no linked system event yet (idempotent; also repairs legacy
  *  orders on a duplicate capture). Cancelled orders get none here:
  *  their cancellation event is the timeline entry. */
 private function ensureOrderEvent(Merchant $merchant,
  Conversation $conversation, Order $order): void {
  if ($order->status === 'cancelled') return;
  $has = Message::where('tenant_id', $merchant->id)
   ->where('conversation_id', $conversation->id)
   ->where('order_id', $order->id)->where('role', 'system')->exists();
  if ($has) return;
  $confirmed = $order->customer_confirmed_at !== null;
  $event = $confirmed ? 'order_confirmed' : 'order_created';
  OrderEventRecorder::record($merchant, $conversation, $order, $event,
   $confirmed ? "Order #{$order->id} confirmed. Total {$order->due_amount}."
    : "Order #{$order->id} created. Total {$order->due_amount}.",
   "system:order:{$order->id}:{$event}");
 }
 private function findExisting(Merchant $merchant, Conversation $conversation,
  string $idempotencyKey): ?Order {
  return Order::where('tenant_id', $merchant->id)
   ->where('conversation_id', $conversation->id)
   ->where('idempotency_key', $idempotencyKey)->with('items')->first();
 }
}
