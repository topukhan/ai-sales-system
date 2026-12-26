<?php
namespace Tests\Feature;
use App\Conversation\ConversationState;
use App\Messenger\MessengerClient;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\MessengerPage;
use App\Models\Order;
use App\Models\Product;
use App\Orders\OrderCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
/**
 * Golden transcripts for the mode state machine
 * BROWSING|ORDERING|CONFIRMING|HANDOFF. Invariant: the order-slot
 * prompt ("shudhu eta lagbe" / "just need") appears ONLY in ORDERING.
 */
class ConversationStateMachineTest extends TestCase {
 use RefreshDatabase;
 private FakeMessengerClient $client;
 private int $seq = 0;
 protected function setUp(): void {
  parent::setUp();
  config(['messenger.verify_token' => 'verify-test',
   'messenger.app_secret' => 'secret-test',
   'messenger.page_access_token' => 'token-test']);
  $this->client = new FakeMessengerClient;
  $this->app->instance(MessengerClient::class, $this->client);
 }
 private function shop(): Merchant {
  $m = Merchant::factory()->create(['cod_enabled' => true]);
  foreach ([['Pain Relief Balm', '700.00'], ['Magnesium Oil Spray', '560.00'],
   ['Tallow Moisturizer', '750.00'], ['Bath Bomb', '450.00'],
   ['Shampoo Bar', '300.00']] as [$n, $p]) {
   $product = new Product(['name' => $n, 'price' => $p,
    'availability_status' => 'in_stock']);
   $product->tenant_id = $m->id; $product->save();
  }
  $page = new MessengerPage(['page_id' => '111', 'is_active' => true]);
  $page->tenant_id = $m->id; $page->save();
  return $m;
 }
 private function send(string $text, ?string $payload = null,
  string $psid = 'psid-1'): string {
  $message = ['mid' => 'm'.(++$this->seq), 'text' => $text];
  if ($payload) $message['quick_reply'] = ['payload' => $payload];
  $payloadBody = ['object' => 'page', 'entry' => [['id' => '111',
   'messaging' => [['sender' => ['id' => $psid],
    'recipient' => ['id' => '111'], 'message' => $message]]]]];
  $body = json_encode($payloadBody);
  $this->call('POST', '/api/messenger/webhook', [], [], [],
   ['CONTENT_TYPE' => 'application/json',
    'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secret-test')],
   $body)->assertOk();
  return $this->client->sent[count($this->client->sent) - 1][2];
 }
 private function mode(): string {
  return ConversationState::mode(Conversation::latest('id')->first());
 }
 private function assertNoSlotPrompt(string $reply): void {
  $this->assertStringNotContainsString('shudhu eta lagbe', $reply);
  $this->assertStringNotContainsString('just need', $reply);
  $this->assertStringNotContainsString('শুধু এটা দরকার', $reply);
 }
 /** The exact failing transcript from Topu's screenshot. */
 public function test_golden_catalog_bestseller_search_spray(): void {
  $this->shop();
  // Prior order history exists (the poison): complete order first.
  $r = $this->send("Tallow Moisturizer order korte chai\nNam: Rahim Uddin\n"
   ."01712345678\nThikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertStringContainsString('Order confirm hoyeche', $r);
  $this->assertSame('BROWSING', $this->mode());

  $r = $this->send('Gimme catalog');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('1. Bath Bomb — 450.00', $r);
  $this->assertSame('BROWSING', $this->mode());

  $r = $this->send('Bestseller');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('Tallow Moisturizer — 750.00', $r);
  $this->assertSame('BROWSING', $this->mode());

  $r = $this->send('Pain relif');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('Pain Relief Balm — 700.00', $r);
  $this->assertStringNotContainsString('Bath Bomb', $r);

  $r = $this->send('Spray type kichu nai');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('Magnesium Oil Spray — 560.00', $r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertSame(1, Order::count()); // browsing created nothing
 }
 public function test_ui_payload_outranks_text(): void {
  $this->shop();
  $this->send('Gimme catalog');
  // Button payload says bestseller even if display text is ambiguous.
  $r = $this->send('order', 'catalog:bestseller');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('Here is our catalog:', $r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertSame(0, Order::count());
 }
 public function test_browsing_clears_pending_cancel(): void {
  $this->shop();
  $this->send("Tallow Moisturizer order korte chai\nNam: Rahim Uddin\n"
   ."01712345678\nThikana: House 5, Road 2, Dhanmondi, Dhaka");
  $r = $this->send('Cancel koren');
  $this->assertStringContainsString('cancel korte chan', $r);
  $this->assertSame('CONFIRMING', $this->mode());
  $this->assertNotNull(Conversation::latest('id')->first()->pending_action);
  // Topic change to browsing: pending confirmation lapses, a later
  // "ha" must not cancel.
  $r = $this->send('Gimme catalog');
  $this->assertNoSlotPrompt($r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertNull(Conversation::latest('id')->first()->pending_action);
  $this->send('ha');
  $this->assertNotSame('cancelled', Order::first()->status);
 }
 public function test_order_browse_resume(): void {
  $this->shop();
  $r = $this->send("Tallow Moisturizer order korte chai\nNam: Rahim Uddin");
  $this->assertSame('ORDERING', $this->mode());
  $this->assertStringContainsString('shudhu eta lagbe', $r);
  $this->assertStringContainsString('mobile number', $r);
  $this->assertStringNotContainsString('apnar nam', $r);

  $r = $this->send('Bestseller');
  $this->assertNoSlotPrompt($r);
  $this->assertSame('BROWSING', $this->mode());

  // Resume: known product+name are not re-asked.
  $r = $this->send('order korte chai');
  $this->assertSame('ORDERING', $this->mode());
  $this->assertStringContainsString('mobile number', $r);
  $this->assertStringNotContainsString('apnar nam', $r);
  $this->assertStringNotContainsString('kon product', $r);

  $r = $this->send("01712345678\nThikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertStringContainsString('Order confirm hoyeche', $r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertSame(1, Order::count());
 }
 public function test_slot_prompt_invariant_outside_ordering(): void {
  $m = $this->shop();
  foreach (['BROWSING', 'CONFIRMING', 'HANDOFF'] as $mode) {
   $c = Conversation::create(['tenant_id' => $m->id, 'status' => 'open',
    'channel' => 'messenger',
    'context_slots' => ['_mode' => $mode, '_order_collecting' => true]]);
   $reply = app(OrderCaptureService::class)->handle($m, $c,
    [['role' => 'user', 'body' => 'order korte chai']],
    ['intent' => true, 'intent_type' => 'order',
     'capture_allowed' => true, 'product_id' => null, 'quantity' => 1,
     'customer_name' => null, 'phone' => null, 'address' => null]);
   $this->assertNull($reply, "slot prompt leaked in {$mode}");
  }
  $this->assertSame(0, Order::count());
 }
 /** Exact live transcript (2026-12-25 23:47): browsing phrases must
  * exit ORDERING, and "Order for 4th" picks the 4th shown product. */
 public function test_golden_live_browsing_then_order_fourth(): void {
  $this->shop();
  // Mid-ordering with name known + a pending confirmation: the poison.
  $r = $this->send("Tallow Moisturizer order korte chai\nNam: Rahim Uddin");
  $this->assertSame('ORDERING', $this->mode());
  Conversation::latest('id')->first()->update(['pending_action' =>
   ['type' => 'cancel_confirmation', 'order_id' => 999,
    'created_at' => now()->toIso8601String()]]);

  $r = $this->send('List deu abr');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('1. Bath Bomb — 450.00', $r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertNull(Conversation::latest('id')->first()->pending_action);

  $r = $this->send('Ki boltecho');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('1. Bath Bomb — 450.00', $r);
  $this->assertSame('BROWSING', $this->mode());

  $r = $this->send('Ki ache');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('Bath Bomb — 450.00', $r);
  $this->assertSame('BROWSING', $this->mode());

  $r = $this->send('Tumi suggest koro moisturizer');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('Tallow Moisturizer — 750.00', $r);
  $this->assertStringNotContainsString('Bath Bomb', $r);
  $this->assertSame('BROWSING', $this->mode());

  $r = $this->send('Na r kichu nai');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('Bath Bomb — 450.00', $r);
  $this->assertStringNotContainsString('Tallow Moisturizer', $r);
  $this->assertSame('BROWSING', $this->mode());

  $r = $this->send('Bestseller');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('4. Shampoo Bar — 300.00', $r);
  $this->assertSame('BROWSING', $this->mode());

  $r = $this->send('Order for 4th');
  $this->assertSame('ORDERING', $this->mode());
  $this->assertStringContainsString('mobile number', $r);
  $this->assertStringContainsString('delivery address', $r);
  $this->assertStringNotContainsString('apnar nam', $r); // name known
  $this->assertStringNotContainsString('kon product', $r); // 4th chosen
  $shampoo = Product::where('name', 'Shampoo Bar')->first();
  $this->assertSame($shampoo->id,
   Conversation::latest('id')->first()->context_slots['product_id']);
  $this->assertSame(0, Order::count()); // still collecting, not placed
 }
 public function test_ordinal_out_of_bounds_never_slot_prompts(): void {
  $this->shop();
  $this->send('Bestseller');
  $r = $this->send('Order for 9th');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('1', $r);
  $this->assertStringContainsString('5', $r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertSame(0, Order::count());
 }
 /** Live 2026-12-26: "Hi" mid-ordering slot-prompted. Greeting is
  * browsing (no slot, pending lapses, slots kept for resume), but
  * greeting + explicit ordering in one turn still orders. */
 public function test_golden_hi_browsing_and_hi_order_wins(): void {
  $this->shop();
  $r = $this->send("Tallow Moisturizer order korte chai\nNam: Rahim Uddin");
  $this->assertSame('ORDERING', $this->mode());
  Conversation::latest('id')->first()->update(['pending_action' =>
   ['type' => 'cancel_confirmation', 'order_id' => 999,
    'created_at' => now()->toIso8601String()]]);

  $r = $this->send('Hi');
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('Hello!', $r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertNull(Conversation::latest('id')->first()->pending_action);
  $this->assertSame(0, Order::count());
  // Kept slots resume: name/product not re-asked.
  $r = $this->send('order korte chai');
  $this->assertSame('ORDERING', $this->mode());
  $this->assertStringContainsString('mobile number', $r);
  $this->assertStringNotContainsString('apnar nam', $r);
  $this->assertStringNotContainsString('kon product', $r);

  // Smalltalk variants are browsing too.
  foreach (['Assalamu alaikum', 'Kemon acho?', 'Thanks'] as $hi) {
   $r = $this->send($hi);
   $this->assertNoSlotPrompt($r);
   $this->assertSame('BROWSING', $this->mode());
  }
  $this->assertStringContainsString("You're welcome", $r);
 }
 public function test_hi_combined_with_order_intent_orders(): void {
  $this->shop();
  $r = $this->send('Hi, Tallow Moisturizer order korte chai');
  $this->assertSame('ORDERING', $this->mode());
  $this->assertStringContainsString('shudhu eta lagbe', $r);
  $this->assertStringNotContainsString('kon product', $r);
  $r = $this->send("Nam: Rahim Uddin\n01712345678\n"
   ."Thikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertStringContainsString('Order confirm hoyeche', $r);
  $this->assertSame(1, Order::count());
 }
 /** ORDERING idle 30+ min expires on the next message: BROWSING,
  * bare slot answer places nothing, kept slots resume explicitly. */
 public function test_stale_ordering_expires_keeps_slots(): void {
  $this->shop();
  $r = $this->send("Tallow Moisturizer order korte chai\nNam: Rahim Uddin");
  $this->assertSame('ORDERING', $this->mode());

  $this->travel(31)->minutes();
  $r = $this->send("01712345678\nThikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertNoSlotPrompt($r);
  $this->assertStringContainsString('pause', $r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertSame(0, Order::count());
  $slots = Conversation::latest('id')->first()->context_slots;
  $this->assertSame('Rahim Uddin', $slots['customer_name']); // kept
  $this->assertNotEmpty($slots['product_id']);

  // Explicit resume completes with kept + already-given details,
  // re-asking nothing.
  $r = $this->send('order korte chai');
  $this->assertStringContainsString('Order confirm hoyeche', $r);
  $this->assertStringNotContainsString('apnar nam', $r);
  $this->assertStringNotContainsString('kon product', $r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertSame(1, Order::count());
  $this->travelBack();
 }
 /** Ordinal against a list shown before snapshots existed: snapshot
  * is reconstructed from the last assistant numbered list. */
 public function test_ordinal_reconstructs_snapshot_from_old_list(): void {
  $this->shop();
  $r = $this->send('Gimme catalog');
  $this->assertStringContainsString('4. Shampoo Bar — 300.00', $r);
  // Simulate the pre-snapshot conversation from the screenshot.
  $c = Conversation::latest('id')->first();
  $slots = $c->context_slots;
  unset($slots['_last_shown_product_ids'], $slots['_last_shown_numbers']);
  $c->update(['context_slots' => $slots]);

  $r = $this->send('Hi'); // intervening smalltalk, list still last shown
  $this->assertNoSlotPrompt($r);
  $r = $this->send('Order for 4th');
  $this->assertSame('ORDERING', $this->mode());
  $this->assertStringNotContainsString('kon product', $r);
  $shampoo = Product::where('name', 'Shampoo Bar')->first();
  $this->assertSame($shampoo->id,
   Conversation::latest('id')->first()->context_slots['product_id']);
  $this->assertSame(0, Order::count());
 }

 /** Live 2026-12-26 screenshot: Bestseller list 1-5, then bare "4th"
  * answered "No matches" (catalog search). Bare ordinal must select
  * product 4, show details, ask order/quantity — then a bare number
  * is the quantity answer, not a new selection. */
 public function test_golden_bare_ordinal_selects_then_quantity(): void {
  $this->shop();
  $r = $this->send('Bestseller');
  $this->assertStringContainsString('4. Shampoo Bar — 300.00', $r);

  $r = $this->send('4th');
  $this->assertNoSlotPrompt($r);
  $this->assertStringNotContainsString('No matches', $r);
  $this->assertStringContainsString('4. Shampoo Bar — 300.00', $r);
  $this->assertStringContainsString('How many do you need?', $r);
  $this->assertSame('BROWSING', $this->mode());
  $this->assertSame(0, Order::count());
  $slots = Conversation::latest('id')->first()->context_slots;
  $shampoo = Product::where('name', 'Shampoo Bar')->first();
  $this->assertSame($shampoo->id, $slots['_selected_product_id']);
  $this->assertSame('quantity', $slots['_pending_question']);

  // Quantity pending guard: "2" = 2 pieces of Shampoo, not product 2.
  $r = $this->send('2');
  $this->assertSame('ORDERING', $this->mode());
  $this->assertStringContainsString('mobile number', $r);
  $this->assertStringNotContainsString('which product', $r);
  $slots = Conversation::latest('id')->first()->context_slots;
  $this->assertSame($shampoo->id, $slots['product_id']);
  $this->assertSame(2, $slots['quantity']);
  $this->assertArrayNotHasKey('_pending_question', $slots);

  $r = $this->send("Nam: Rahim Uddin\n01712345678\n"
   ."Thikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertStringContainsString('Order confirm hoyeche', $r);
  $order = Order::first();
  $this->assertSame(2, $order->items->first()->quantity);
  $this->assertSame('Shampoo Bar', $order->items->first()->name);
 }
 public function test_bare_ordinal_variants(): void {
  $this->shop();
  foreach (['4', 'the 4th', 'fourth'] as $i => $turn) {
   $psid = 'psid-var-'.$i;
   $this->send('Bestseller', null, $psid);
   $r = $this->send($turn, null, $psid);
   $this->assertNoSlotPrompt($r);
   $this->assertStringNotContainsString('No matches', $r);
   $this->assertStringContainsString('Shampoo Bar — 300.00', $r);
   $this->assertStringContainsString('How many do you need?', $r);
   $this->assertSame('BROWSING', $this->mode());
  }
  $this->assertSame(0, Order::count());
 }
 public function test_bare_ordinal_out_of_range_and_no_list(): void {
  $this->shop();
  // No list shown yet: never guess, never search.
  $r = $this->send('4th');
  $this->assertNoSlotPrompt($r);
  $this->assertStringNotContainsString('No matches', $r);
  $this->assertStringContainsString('list first', $r);
  $this->assertSame('BROWSING', $this->mode());

  $this->send('Bestseller');
  foreach (['9th', '0'] as $turn) {
   $r = $this->send($turn);
   $this->assertNoSlotPrompt($r);
   $this->assertStringNotContainsString('No matches', $r);
   $this->assertStringContainsString('1 to 5', $r);
   $this->assertSame('BROWSING', $this->mode());
  }
  // Snapshot survives the invalid turns.
  $r = $this->send('4th');
  $this->assertStringContainsString('Shampoo Bar — 300.00', $r);
  $this->assertSame(0, Order::count());
 }
 public function test_quantity_pending_guards(): void {
  $this->shop();
  $this->send('Bestseller');
  $this->send('4th');
  // Invalid quantity: re-ask, pending question kept.
  $r = $this->send('0');
  $this->assertStringContainsString('1 to 100', $r);
  $this->assertSame('quantity',
   Conversation::latest('id')->first()->context_slots['_pending_question']);
  // "2 ta" is also a quantity answer.
  $r = $this->send('2 ta');
  $this->assertSame('ORDERING', $this->mode());
  $this->assertSame(2,
   Conversation::latest('id')->first()->context_slots['quantity']);
 }
 public function test_selection_then_details_orders_quantity_one(): void {
  $this->shop();
  $this->send('Bestseller');
  $this->send('4th');
  $r = $this->send("Nam: Rahim Uddin\n01712345678\n"
   ."Thikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertStringContainsString('Order confirm hoyeche', $r);
  $this->assertSame('Shampoo Bar', Order::first()->items->first()->name);
  $this->assertSame(1, Order::first()->items->first()->quantity);
 }
 /** Mid-ORDERING with a product known, bare "4" is quantity, never a
  * reselection from the old list. */
 public function test_bare_number_mid_ordering_is_quantity(): void {
  $this->shop();
  $this->send('Bestseller');
  $r = $this->send("Tallow Moisturizer order korte chai\nNam: Rahim Uddin");
  $this->assertSame('ORDERING', $this->mode());
  $r = $this->send('4');
  $this->assertSame('ORDERING', $this->mode());
  $this->assertStringContainsString('mobile number', $r);
  $slots = Conversation::latest('id')->first()->context_slots;
  $tallow = Product::where('name', 'Tallow Moisturizer')->first();
  $this->assertSame($tallow->id, $slots['product_id']); // not Shampoo
  $this->assertSame(4, $slots['quantity']);
  $r = $this->send("01712345678\nThikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertStringContainsString('Order confirm hoyeche', $r);
  $this->assertSame(4, Order::first()->items->first()->quantity);
 }
 /** Bare number during cancel confirmation: no selection, no cancel. */
 public function test_bare_ordinal_during_cancel_pending(): void {
  $this->shop();
  $this->send("Tallow Moisturizer order korte chai\nNam: Rahim Uddin\n"
   ."01712345678\nThikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->send('Bestseller');
  $r = $this->send('Cancel koren');
  $this->assertStringContainsString('cancel korte chan', $r);
  $r = $this->send('4th');
  $this->assertStringContainsString('cancel korte chan', $r);
  $this->assertStringNotContainsString('Shampoo Bar', $r);
  $this->assertNotSame('cancelled', Order::first()->status);
  $this->assertSame('CONFIRMING', $this->mode());
 }
 public function test_handoff_mode(): void {
  $this->shop();
  $r = $this->send('human er sathe kotha bolbo, manush den');
  $this->assertSame('HANDOFF', $this->mode());
  $this->assertNoSlotPrompt($r);
 }
}
