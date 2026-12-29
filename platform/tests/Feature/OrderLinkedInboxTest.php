<?php
namespace Tests\Feature;
use App\Conversation\SalesConversationService;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use App\Orders\OrderCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
// Order-linked inbox: system events carry order_id + metadata, inbox
// show exposes message.order (current state) and linked_orders with a
// per-order timeline, all tenant-scoped; backfill is idempotent.
class OrderLinkedInboxTest extends TestCase {
 use RefreshDatabase;
 private function shop(array $attrs = []): array {
  $m = Merchant::factory()->create(array_merge(
   ['delivery_charge' => '60.00', 'ai_waive_limit' => '100.00',
    'cod_enabled' => true, 'cod_fee' => '0.00'], $attrs));
  $p = new Product(['name' => 'Winter Jacket', 'price' => '1500.00']);
  $p->tenant_id = $m->id; $p->save();
  $w = new Widget(['allowed_origins' => ['https://shop.example']]);
  $w->tenant_id = $m->id; $w->save();
  $u = User::factory()->create(); $m->users()->attach($u->id, ['role' => 'owner']);
  $c = Conversation::create(['tenant_id' => $m->id, 'widget_id' => $w->id,
   'visitor_token_hash' => hash('sha256', 'tok'), 'status' => 'open']);
  return [$m, $p, $w, $u, $c];
 }
 private function capture(Merchant $m, Product $p, Conversation $c): Order {
  $c->update(['context_slots' => ['_mode' => 'ORDERING']]);
  $history = [['id' => 1, 'role' => 'user', 'body' => 'order korte chai']];
  $reply = app(OrderCaptureService::class)->handle($m, $c, $history, [
   'intent' => true, 'intent_type' => 'order', 'capture_allowed' => true,
   'product_id' => $p->id, 'quantity' => 1, 'customer_name' => 'Rahim Uddin',
   'phone' => '01712345678',
   'address' => 'House 5, Road 2, Dhanmondi, Dhaka']);
  $this->assertNotNull($reply);
  return Order::where('tenant_id', $m->id)->firstOrFail();
 }
 private function event(string $name): Message {
  return Message::where('role', 'system')->get()
   ->first(fn ($m) => ($m->metadata['event'] ?? null) === $name)
   ?? $this->fail("missing system event {$name}");
 }
 public function test_capture_creates_linked_confirmed_event_once(): void {
  [$m, $p, , , $c] = $this->shop();
  $o = $this->capture($m, $p, $c);
  $this->capture($m, $p, $c); // duplicate capture: no second event
  $e = $this->event('order_confirmed');
  $this->assertSame($o->id, $e->order_id);
  $this->assertSame(['event' => 'order_confirmed', 'order_id' => $o->id,
   'status' => 'pending', 'total' => '1560.00'], $e->metadata);
  $this->assertSame(1, Message::where('role', 'system')
   ->where('order_id', $o->id)->count());
  $this->assertSame($o->id, $e->order->id); // relation
 }
 public function test_waive_discount_modify_cancel_events_are_linked(): void {
  [$m, $p, , , $c] = $this->shop();
  $o = $this->capture($m, $p, $c);
  $svc = app(SalesConversationService::class);
  $turn = function (array $x) use ($svc, $m, $c) {
   $v = Message::create(['tenant_id' => $m->id, 'conversation_id' => $c->id,
    'role' => 'visitor', 'body' => 'x']);
   return $svc->handle($m, $c->fresh(), $v,
    [['id' => $v->id, 'role' => 'user', 'body' => 'order']], $x);
  };
  $turn(['intent_type' => 'negotiate']); // waive 60 within limit 100
  $turn(['intent_type' => 'negotiate', 'negotiate_kind' => 'discount',
   'requested_discount' => '100.00']);
  $turn(['intent_type' => 'modify',
   'modify_address' => 'House 9, Road 3, Uttara, Dhaka']);
  $turn(['intent_type' => 'cancel']);
  $turn(['intent_type' => 'confirm', 'response' => 'yes']);
  $this->assertSame('cancelled', $o->fresh()->status);
  foreach (['delivery_waived', 'discount_applied', 'order_modified',
   'order_cancelled'] as $name) {
   $e = $this->event($name);
   $this->assertSame($o->id, $e->order_id, $name);
   $this->assertSame($o->id, $e->metadata['order_id'], $name);
   $this->assertArrayHasKey('status', $e->metadata, $name);
   $this->assertArrayHasKey('total', $e->metadata, $name);
  }
  $this->assertSame('60.00', $this->event('delivery_waived')->metadata['waived']);
  $this->assertSame('100.00', $this->event('discount_applied')->metadata['discount']);
  $this->assertSame(['address'], $this->event('order_modified')->metadata['changes']);
  $this->assertSame('cancelled', $this->event('order_cancelled')->metadata['status']);
  // Snapshot totals move with each change: 1560 -> 1500 -> 1400.
  $this->assertSame('1500.00', $this->event('delivery_waived')->metadata['total']);
  $this->assertSame('1400.00', $this->event('discount_applied')->metadata['total']);
 }
 public function test_merchant_confirm_cancel_and_inbox_shape(): void {
  [$m, $p, , $u, $c] = $this->shop();
  $o = $this->capture($m, $p, $c);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/inbox/orders/{$o->id}/status",
   ['status' => 'confirmed'])->assertOk();
  $e = $this->event('order_merchant_confirmed');
  $this->assertSame($o->id, $e->order_id);
  $this->assertSame('confirmed', $e->metadata['status']);
  // Second order in same conversation, merchant-cancelled.
  $o2 = Order::create(['tenant_id' => $m->id, 'conversation_id' => $c->id,
   'status' => 'pending', 'idempotency_key' => 'k2', 'total' => '10.00',
   'due_amount' => '10.00', 'grand_total' => '10.00']);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/inbox/orders/{$o2->id}/status",
   ['status' => 'cancelled'])->assertOk();
  $this->assertSame($o2->id, $this->event('order_merchant_cancelled')->order_id);

  $data = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->getJson("/inbox/conversations/{$c->id}")
   ->assertOk()->json();
  $this->assertCount(2, $data['linked_orders']);
  [$first, $second] = $data['linked_orders'];
  $this->assertSame($o->id, $first['id']);
  $this->assertSame('Winter Jacket', $first['items'][0]['name']);
  $this->assertSame(['order_confirmed', 'order_merchant_confirmed'],
   array_column($first['timeline'], 'event'));
  $this->assertSame('pending', $first['timeline'][0]['metadata']['status']);
  $this->assertSame(['order_merchant_cancelled'],
   array_column($second['timeline'], 'event'));
  // message.order is CURRENT state even on the older event message.
  $created = collect($data['messages'])->first(
   fn ($x) => ($x['metadata']['event'] ?? null) === 'order_confirmed');
  $this->assertSame('confirmed', $created['order']['status']);
  $this->assertSame('1560.00', $created['order']['total']);
  $this->assertSame('Winter Jacket', $created['order']['items'][0]['name']);
  $plain = collect($data['messages'])->first(
   fn ($x) => $x['role'] !== 'system');
  if ($plain) { $this->assertNull($plain['order']); }
  $this->assertSame($o->id, $data['active_order']['id']);
 }
 public function test_cross_tenant_order_link_never_leaks(): void {
  [$m, $p, , $u, $c] = $this->shop();
  [, , , $otherUser, $otherC] = $this->shop();
  $o = $this->capture($m, $p, $c);
  // Corrupt/legacy rows: my message pointing at their order is
  // impossible here, so point their message at my order and check
  // both directions resolve to nothing for the wrong tenant.
  Message::create(['tenant_id' => $otherC->tenant_id,
   'conversation_id' => $otherC->id, 'role' => 'system',
   'body' => "Order #{$o->id} confirmed.", 'order_id' => $o->id,
   'metadata' => ['event' => 'order_confirmed', 'order_id' => $o->id,
    'status' => 'pending', 'total' => '1560.00']]);
  $theirs = $this->actingAsMerchant($otherUser, $otherUser->merchants()->firstOrFail())
   ->getJson("/inbox/conversations/{$otherC->id}")->assertOk()->json();
  $this->assertSame([], $theirs['linked_orders']);
  $this->assertNull($theirs['messages'][0]['order']);
  $this->actingAsMerchant($otherUser, $otherUser->merchants()->firstOrFail())->getJson("/inbox/conversations/{$c->id}")
   ->assertNotFound();
  $mine = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->getJson("/inbox/conversations/{$c->id}")
   ->assertOk()->json();
  $this->assertCount(1, $mine['linked_orders']);
  $this->assertCount(1, $mine['linked_orders'][0]['timeline']);
 }
 public function test_backfill_links_legacy_and_creates_missing_idempotently(): void {
  [$m, , , , $c] = $this->shop();
  [, , , , $otherC] = $this->shop();
  $mk = fn (string $status, string $key, $conv = null, $tenant = null) =>
   Order::create(['tenant_id' => $tenant ?? $m->id,
    'conversation_id' => ($conv ?? $c)->id, 'status' => $status,
    'idempotency_key' => $key, 'total' => '100.00',
    'due_amount' => '100.00', 'grand_total' => '100.00']);
  $pending = $mk('pending', 'b1');
  $confirmed = $mk('confirmed', 'b2');
  $cancelled = $mk('cancelled', 'b3');
  // Legacy unlinked system message for the confirmed order.
  $legacy = Message::create(['tenant_id' => $m->id, 'conversation_id' => $c->id,
   'role' => 'system', 'body' => "Delivery charge 60.00 waived on order #{$confirmed->id}; new total 100.00."]);
  // Cross-tenant mention must stay unlinked.
  $foreign = Message::create(['tenant_id' => $otherC->tenant_id,
   'conversation_id' => $otherC->id, 'role' => 'system',
   'body' => "Order #{$pending->id} cancelled after customer confirmation."]);

  $migration = require database_path(
   'migrations/legacy/2026_12_25_000014_backfill_order_system_events.php');
  $migration->up();
  $migration->up(); // idempotent

  $this->assertSame($confirmed->id, $legacy->fresh()->order_id);
  $this->assertSame('delivery_waived', $legacy->fresh()->metadata['event']);
  $this->assertNull($foreign->fresh()->order_id);
  foreach ([[$pending, 'order_created'], [$cancelled, 'order_cancelled']] as [$order, $event]) {
   $events = Message::where('role', 'system')->where('order_id', $order->id)->get();
   $this->assertCount(1, $events, $event);
   $this->assertSame($event, $events[0]->metadata['event']);
   $this->assertSame($order->status, $events[0]->metadata['status']);
   $this->assertSame('100.00', $events[0]->metadata['total']);
   $this->assertTrue($events[0]->metadata['backfilled']);
  }
  // Confirmed order already had a (now linked) event: none created.
  $this->assertSame(1, Message::where('role', 'system')
   ->where('order_id', $confirmed->id)->count());
 }
}
