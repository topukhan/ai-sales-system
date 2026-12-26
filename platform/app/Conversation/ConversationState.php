<?php
namespace App\Conversation;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Order;
/**
 * DB-authoritative conversation state. History and the model only
 * propose; this is what is true: the active order (latest pending or
 * confirmed in this conversation), slots already known (never re-ask),
 * merchant pricing policy, handling mode and any pending action.
 * Passed to the AI provider on every reply and used by
 * SalesConversationService to authorize post-order changes.
 */
class ConversationState {
 public static function activeOrder(Merchant $merchant,
  Conversation $conversation): ?Order {
  return Order::where('tenant_id', $merchant->id)
   ->where('conversation_id', $conversation->id)
   ->whereIn('status', ['pending', 'confirmed'])
   ->with('items')->latest('id')->first();
 }
 public const MODES = ['BROWSING', 'ORDERING', 'CONFIRMING', 'HANDOFF'];
 /** Explicit conversation mode; legacy rows derive from existing flags. */
 public static function mode(Conversation $conversation): string {
  if (($conversation->handling_mode ?? 'ai') === 'human') return 'HANDOFF';
  $mode = ($conversation->context_slots ?? [])['_mode'] ?? null;
  if (in_array($mode, self::MODES, true)) return $mode;
  if (($conversation->pending_action['type'] ?? null) === 'cancel_confirmation') {
   return 'CONFIRMING';
  }
  return !empty(($conversation->context_slots ?? [])['_order_collecting'])
   ? 'ORDERING' : 'BROWSING';
 }
 public static function build(Merchant $merchant,
  Conversation $conversation): array {
  $order = self::activeOrder($merchant, $conversation);
  $slots = collect($conversation->context_slots ?? [])
   ->reject(fn ($v, $k) => str_starts_with((string) $k, '_') || $v === null || $v === '')
   ->all();
  if (!$order && empty(($conversation->context_slots ?? [])['_order_collecting'])) {
   $latest = Order::where('tenant_id', $merchant->id)
    ->where('conversation_id', $conversation->id)->latest('id')->first();
   if ($latest?->status === 'cancelled') $slots = [];
  }
  if ($order) {
   // The order row outranks remembered slots for its own fields.
   $slots = array_merge($slots, array_filter([
    'customer_name' => $order->customer_name,
    'phone' => $order->customer_phone,
    'address' => $order->delivery_address,
   ]));
  }
  return [
   'mode' => self::mode($conversation),
   'handling_mode' => $conversation->handling_mode ?? 'ai',
   'conversation_status' => $conversation->status,
   'known_slots' => $slots,
   'pending_action' => $conversation->pending_action,
   'pricing_policy' => [
    'delivery_charge' => (string) $merchant->delivery_charge,
    'free_delivery_threshold' => $merchant->free_delivery_threshold !== null
     ? (string) $merchant->free_delivery_threshold : null,
    'ai_waive_limit' => (string) ($merchant->ai_waive_limit ?? '0.00'),
    'cod_enabled' => (bool) $merchant->cod_enabled,
    'cod_fee' => (string) $merchant->cod_fee,
   ],
   'active_order' => $order ? [
    'id' => $order->id,
    'status' => $order->status,
    'customer_confirmed' => $order->customer_confirmed_at !== null,
    'items' => $order->items->map(fn ($i) => [
     'product_id' => $i->product_id, 'name' => $i->name,
     'quantity' => $i->quantity, 'unit_price' => (string) $i->unit_price,
     'line_total' => (string) $i->line_total])->values()->all(),
    'subtotal' => (string) $order->subtotal,
    'discount' => (string) $order->discount,
    'delivery_charge' => (string) $order->delivery_charge,
    'cod_fee' => (string) $order->cod_fee,
    'grand_total' => (string) $order->grand_total,
    'due_amount' => (string) $order->due_amount,
    'payment_method' => $order->payment_method,
    'customer_name' => $order->customer_name,
    'phone' => $order->customer_phone,
    'address' => $order->delivery_address,
   ] : null,
  ];
 }
}
