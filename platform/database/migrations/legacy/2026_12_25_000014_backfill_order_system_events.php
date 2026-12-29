<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
// Backfill order-linked system events for orders/messages that predate
// messages.order_id + messages.metadata. Idempotent: re-running up()
// links nothing twice and creates no duplicate events.
//  1. Link existing system messages mentioning "#<id>" when that order
//     belongs to the same tenant AND conversation (never cross-tenant).
//  2. For every order with a conversation that still has no linked
//     system event, create one from its current status.
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasColumn('messages', 'order_id')) return;
  $this->linkMentionedOrders();
  $this->createMissingOrderEvents();
 }
 private function linkMentionedOrders(): void {
  DB::table('messages')->where('role', 'system')->whereNull('order_id')
   ->orderBy('id')->chunkById(200, function ($messages) {
    foreach ($messages as $m) {
     if (!preg_match('/#(\d+)/', (string) $m->body, $hit)) continue;
     $order = DB::table('orders')->where('id', (int) $hit[1])
      ->where('tenant_id', $m->tenant_id)
      ->where('conversation_id', $m->conversation_id)->first();
     if (!$order) continue; // other tenant/conversation: never link
     $update = ['order_id' => $order->id];
     if (empty($m->metadata)) {
      $update['metadata'] = json_encode($this->metadata(
       $this->eventFromBody((string) $m->body), $order));
     }
     DB::table('messages')->where('id', $m->id)->update($update);
    }
   });
 }
 private function createMissingOrderEvents(): void {
  DB::table('orders')->whereNotNull('conversation_id')
   ->orderBy('id')->chunkById(200, function ($orders) {
    foreach ($orders as $order) {
     $exists = DB::table('messages')->where('role', 'system')
      ->where('tenant_id', $order->tenant_id)
      ->where('conversation_id', $order->conversation_id)
      ->where('order_id', $order->id)->exists();
     if ($exists) continue;
     $event = match ($order->status) {
      'confirmed' => 'order_confirmed',
      'cancelled' => 'order_cancelled',
      default => 'order_created',
     };
     $label = match ($event) {
      'order_confirmed' => 'confirmed',
      'order_cancelled' => 'cancelled',
      default => 'created',
     };
     $channel = DB::table('conversations')->where('id', $order->conversation_id)
      ->where('tenant_id', $order->tenant_id)->value('channel') ?? 'website';
     $at = $event === 'order_created'
      ? $order->created_at : ($order->updated_at ?? $order->created_at);
     DB::table('messages')->insertOrIgnore([
      'tenant_id' => $order->tenant_id,
      'conversation_id' => $order->conversation_id,
      'order_id' => $order->id,
      'role' => 'system',
      'body' => "Order #{$order->id} {$label}.",
      'client_message_id' => "backfill:order:{$order->id}:{$event}",
      'channel' => $channel,
      'metadata' => json_encode($this->metadata($event, $order)
       + ['backfilled' => true]),
      'created_at' => $at, 'updated_at' => $at,
     ]);
    }
   });
 }
 private function metadata(string $event, object $order): array {
  return ['event' => $event, 'order_id' => (int) $order->id,
   'status' => $order->status,
   // Raw DB rows have no decimal cast (SQLite yields "100"): normalize.
   'total' => bcadd((string) ($order->due_amount ?? $order->grand_total
    ?? $order->total ?? '0'), '0', 2)];
 }
 private function eventFromBody(string $body): string {
  $b = mb_strtolower($body);
  return match (true) {
   str_contains($b, 'cancelled') => 'order_cancelled',
   str_contains($b, 'waived') => 'delivery_waived',
   str_contains($b, 'discount') => 'discount_applied',
   str_contains($b, 'modified') => 'order_modified',
   str_contains($b, 'confirmed') => 'order_confirmed',
   default => 'order_event',
  };
 }
 public function down(): void {
  // Remove only rows this backfill created; links/metadata added to
  // pre-existing messages are left (schema rollback drops the columns).
  if (Schema::hasColumn('messages', 'order_id')) {
   DB::table('messages')->where('client_message_id', 'like', 'backfill:order:%')
    ->delete();
  }
 }
};
