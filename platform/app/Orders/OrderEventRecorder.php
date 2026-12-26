<?php
namespace App\Orders;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Order;
/**
 * The one writer of order-linked system-event messages. Every order
 * lifecycle change (capture, waive, discount, modify, customer/merchant
 * confirm or cancel) records through here so the inbox always gets
 * messages.order_id + metadata {event, order_id, status, total, ...}
 * instead of having to parse the human-readable body. Tenant guard:
 * an order/conversation from another tenant records nothing.
 */
class OrderEventRecorder {
 public static function record(Merchant $merchant, Conversation $conversation,
  ?Order $order, string $event, string $body,
  ?string $clientMessageId = null, array $extra = []): ?Message {
  if ((int) $conversation->tenant_id !== (int) $merchant->id) return null;
  if ($order && ((int) $order->tenant_id !== (int) $merchant->id
   || (int) $order->conversation_id !== (int) $conversation->id)) return null;
  $metadata = $order
   ? array_merge($extra, ['event' => $event, 'order_id' => (int) $order->id,
      'status' => $order->status,
      'total' => (string) ($order->due_amount ?? $order->grand_total
       ?? $order->total ?? '0.00')])
   : array_merge($extra, ['event' => $event]);
  $attrs = ['tenant_id' => $merchant->id, 'role' => 'system', 'body' => $body,
   'order_id' => $order?->id, 'metadata' => $metadata,
   'channel' => $conversation->channel ?? 'website'];
  if ($clientMessageId === null) {
   return Message::create($attrs + ['conversation_id' => $conversation->id]);
  }
  $message = Message::firstOrCreate(
   ['conversation_id' => $conversation->id,
    'client_message_id' => $clientMessageId], $attrs);
  // Legacy row from before order linking: fill the link in place.
  if (!$message->wasRecentlyCreated
   && ($message->order_id === null || $message->metadata === null)) {
   $message->update(['order_id' => $attrs['order_id'],
    'metadata' => $message->metadata ?? $metadata]);
  }
  return $message;
 }
}
