<?php
namespace Tests\Feature;
use App\Ai\GeminiProvider;
use App\Conversation\ConversationState;
use App\Conversation\SalesConversationService;
use App\Messenger\MessengerClient;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\MessengerPage;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
// Golden post-order conversation flows: DB state is authoritative,
// negotiation is bounded by merchant policy, cancel needs explicit
// confirmation, modify recalculates server-side, handoff pauses AI.
class MessengerContextTest extends TestCase {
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
 private function shop(array $attrs = []): Merchant {
  $m = Merchant::factory()->create(array_merge([
   'delivery_charge' => '60.00', 'free_delivery_threshold' => '2000.00',
   'ai_waive_limit' => '0.00', 'cod_enabled' => true, 'cod_fee' => '0.00',
  ], $attrs));
  $p = new Product(['name' => 'Winter Jacket', 'price' => '1500.00']);
  $p->tenant_id = $m->id; $p->save();
  $page = new MessengerPage(['page_id' => '111', 'is_active' => true]);
  $page->tenant_id = $m->id; $page->save();
  return $m;
 }
 private function send(string $text): void {
  $mid = 'm'.(++$this->seq);
  $payload = ['object' => 'page', 'entry' => [['id' => '111', 'messaging' => [[
   'sender' => ['id' => 'psid-1'], 'recipient' => ['id' => '111'],
   'message' => ['mid' => $mid, 'text' => $text]]]]]];
  $body = json_encode($payload);
  $this->call('POST', '/api/messenger/webhook', [], [], [],
   ['CONTENT_TYPE' => 'application/json',
    'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secret-test')],
   $body)->assertOk();
 }
 private function lastReply(): string {
  return $this->client->sent[count($this->client->sent) - 1][2];
 }
 private function placeOrder(bool $confirmed = false): Order {
  $this->send("Winter Jacket order korte chai\nNam: Rahim Uddin\n"
   ."01712345678\nThikana: House 5, Road 2, Dhanmondi, Dhaka");
  $o = Order::firstOrFail();
  $this->assertSame('1560.00', (string) $o->grand_total);
  if ($confirmed) $o->update(['status' => 'confirmed']);
  return $o->fresh();
 }

 public function test_confirmed_free_delivery_declined_then_keep(): void {
  $this->shop(); // threshold 2000 > subtotal 1500, waive limit 0
  $o = $this->placeOrder(confirmed: true);
  $this->send('delivery charge free koren');
  $reply = $this->lastReply();
  $this->assertStringContainsString('2000.00', $reply); // reason given
  $this->assertStringContainsString('cancel korben', $reply); // keep or cancel?
  $o->refresh();
  $this->assertSame('confirmed', $o->status);
  $this->assertSame('60.00', (string) $o->delivery_charge);
  $this->assertSame('cancel_confirmation',
   Conversation::first()->pending_action['type']);
  $this->send('na, order ta rakhben');
  $this->assertStringContainsString('thaklo', $this->lastReply());
  $this->assertSame('confirmed', $o->fresh()->status);
  $this->assertNull(Conversation::first()->pending_action);
 }

 public function test_conditional_cancel_needs_explicit_confirm(): void {
  $this->shop(['free_delivery_threshold' => null]);
  $o = $this->placeOrder(confirmed: true);
  $this->send('delivery free na dile order cancel korbo');
  $this->assertStringContainsString('cancel', $this->lastReply());
  // Conditional demand refused, but NOT cancelled yet.
  $this->assertSame('confirmed', $o->fresh()->status);
  $this->send('ha, cancel koren');
  $this->assertSame('cancelled', $o->fresh()->status);
  $this->assertStringContainsString('cancel kora hoyeche', $this->lastReply());
  $this->assertDatabaseHas('messages', ['role' => 'system',
   'conversation_id' => $o->conversation_id]);
  $this->assertSame(1, AuditLog::where('event', 'order.cancelled_by_customer')->count());
  $this->assertNull(Conversation::first()->pending_action);
 }

 public function test_cancel_koren_then_confirm(): void {
  $this->shop();
  $o = $this->placeOrder();
  $this->send('order cancel koren');
  $this->assertStringContainsString('confirm', $this->lastReply());
  $this->assertSame('pending', $o->fresh()->status); // not yet
  $this->send('confirm');
  $this->assertSame('cancelled', $o->fresh()->status);
 }

 public function test_discount_question_after_cancel_does_not_recreate_order(): void {
  $this->shop();
  $o = $this->placeOrder(confirmed: true);
  $this->send('Cancel koren');
  $this->send('Yes');
  $this->assertSame('cancelled', $o->fresh()->status);
  $slots = Conversation::first()->context_slots ?? [];
  foreach (['product_id', 'quantity', 'customer_name', 'phone', 'address'] as $f) {
   $this->assertArrayNotHasKey($f, $slots);
  }
  $this->assertFalse($slots['_order_collecting'] ?? true);
  // Exact regression: negotiation/question with complete remembered
  // history must not create order #2 from old slots.
  $this->send('Discount ache?');
  $this->assertDatabaseCount('orders', 1);
  $this->assertStringNotContainsString('Order confirm', $this->lastReply());
  $this->send('dam koto?');
  $this->assertDatabaseCount('orders', 1);
  $this->assertStringNotContainsString('Order confirm', $this->lastReply());
 }

 public function test_explicit_reorder_after_cancel_needs_fresh_slots(): void {
  $this->shop();
  $o = $this->placeOrder(confirmed: true);
  $this->send('order cancel koren');
  $this->send('ha, confirm');
  $this->assertSame('cancelled', $o->fresh()->status);
  // Explicit intent alone does not reuse cancelled order details.
  $this->send('abar order korte chai');
  $this->assertDatabaseCount('orders', 1);
  $this->assertStringContainsString('lagbe', $this->lastReply());
  // Fresh slots in the new collection create a genuine new order.
  $this->send("Winter Jacket\nNam: Sara Khan\n01812345678\n"
   ."Thikana: House 9, Road 5, Uttara, Dhaka");
  $this->assertDatabaseCount('orders', 2);
  $new = Order::latest('id')->first();
  $this->assertSame('Sara Khan', $new->customer_name);
  $this->assertSame('01812345678', $new->customer_phone);
  $this->assertStringContainsString('Uttara', $new->delivery_address);
 }

 public function test_question_mid_collection_does_not_capture_then_slot_continues(): void {
  $this->shop();
  $this->send('Winter Jacket order korte chai');
  $this->send('Discount ache?');
  $this->assertDatabaseCount('orders', 0);
  $this->send("Nam: Rahim Uddin\n01712345678\n"
   ."Thikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertDatabaseCount('orders', 1);
 }

 public function test_modify_address_phone_quantity_recalculates(): void {
  $this->shop();
  $o = $this->placeOrder(confirmed: true);
  $this->send('address change koren: House 9, Road 5, Uttara, Dhaka');
  $this->assertStringContainsString('Uttara', $this->lastReply());
  $this->assertStringContainsString('Uttara', $o->fresh()->delivery_address);
  $this->send('number change koren: 01812345678');
  $this->assertSame('01812345678', $o->fresh()->customer_phone);
  $this->assertStringContainsString('01812345678', $this->lastReply());
  $this->send('quantity 2 ta koren');
  $o->refresh()->load('items');
  $this->assertSame(2, $o->items[0]->quantity);
  $this->assertSame('3000.00', (string) $o->subtotal);
  // Threshold crossed server-side: delivery now free, total = subtotal.
  $this->assertSame('0.00', (string) $o->delivery_charge);
  $this->assertSame('3000.00', (string) $o->due_amount);
  $this->assertStringContainsString('3000.00', $this->lastReply());
  $this->assertSame(3, AuditLog::where('event', 'order.modified')->count());
  $slots = Conversation::first()->context_slots;
  $this->assertSame('01812345678', $slots['phone']);
  $this->assertStringContainsString('Uttara', $slots['address']);
 }

 public function test_duplicate_negotiate_is_idempotent(): void {
  $this->shop(['ai_waive_limit' => '100.00']); // 60 waive within limit
  $o = $this->placeOrder(confirmed: true);
  $this->send('delivery free koren');
  $o->refresh();
  $this->assertSame('0.00', (string) $o->delivery_charge);
  $this->assertSame('1500.00', (string) $o->due_amount);
  $this->send('delivery free koren');
  $this->assertStringContainsString('agei free', $this->lastReply());
  $this->assertSame('1500.00', (string) $o->fresh()->due_amount);
  $this->assertSame(1, AuditLog::where('event', 'order.delivery_waived')->count());
  $this->assertSame(1, Message::where('role', 'system')
   ->where('body', 'like', '%waived%')->count());
 }

 public function test_discount_within_limit_and_over_limit_declined(): void {
  $this->shop(['ai_waive_limit' => '100.00']);
  $o = $this->placeOrder(confirmed: true);
  $this->send('500 taka discount den');
  $this->assertStringContainsString('100.00', $this->lastReply());
  $this->assertSame('0.00', (string) $o->fresh()->discount);
  $this->send('100 taka discount den');
  $o->refresh();
  $this->assertSame('100.00', (string) $o->discount);
  $this->assertSame('1460.00', (string) $o->due_amount); // 1500-100+60
  $this->send('100 taka discount den');
  $this->assertSame('1460.00', (string) $o->fresh()->due_amount);
  $this->assertSame(1, AuditLog::where('event', 'order.discount_applied')->count());
 }

 public function test_handoff_pauses_ai_until_merchant_toggles_back(): void {
  $m = $this->shop();
  $this->placeOrder();
  $this->send('manush er sathe kotha bolbo');
  $this->assertStringContainsString('manush', $this->lastReply());
  $c = Conversation::first();
  $this->assertSame('human', $c->handling_mode);
  $this->assertSame('waiting_merchant', $c->status);
  $sent = count($this->client->sent);
  $this->send('Winter Jacket price?');
  $this->assertCount($sent, $this->client->sent); // no AI reply
  $this->assertDatabaseHas('messages', ['role' => 'visitor',
   'body' => 'Winter Jacket price?']); // but persisted
  // Merchant toggles back via inbox API; cross-tenant is 404.
  $owner = User::factory()->create();
  $m->users()->attach($owner->id, ['role' => 'owner']);
  $other = User::factory()->create();
  Merchant::factory()->create()->users()->attach($other->id, ['role' => 'owner']);
  $this->actingAsMerchant($other, $other->merchants()->firstOrFail())
   ->patchJson("/inbox/conversations/{$c->id}/handling", ['handling_mode' => 'ai'])
   ->assertNotFound();
  $this->actingAsMerchant($owner, $owner->merchants()->firstOrFail())->getJson("/inbox/conversations/{$c->id}")
   ->assertOk()->assertJsonPath('handling_mode', 'human')
   ->assertJsonPath('active_order.status', 'pending');
  $this->actingAsMerchant($owner, $owner->merchants()->firstOrFail())
   ->patchJson("/inbox/conversations/{$c->id}/handling", ['handling_mode' => 'ai'])
   ->assertOk()->assertJsonPath('handling_mode', 'ai');
  $this->send('dam koto?');
  $this->assertCount($sent + 1, $this->client->sent);
  $this->assertStringContainsString('Winter Jacket', $this->lastReply());
 }

 public function test_pricing_api_ai_waive_limit(): void {
  $m = $this->shop();
  $u = User::factory()->create();
  $m->users()->attach($u->id, ['role' => 'owner']);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->getJson('/pricing')
   ->assertOk()->assertJsonPath('ai_waive_limit', '0.00');
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->putJson('/pricing', [
   'delivery_charge' => 60, 'free_delivery_threshold' => 2000,
   'cod_enabled' => true, 'cod_fee' => 0, 'ai_waive_limit' => 80,
  ])->assertOk()->assertJsonPath('ai_waive_limit', '80.00');
  // Omitting it (older client) keeps the saved limit.
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->putJson('/pricing', [
   'delivery_charge' => 60, 'free_delivery_threshold' => null,
   'cod_enabled' => true, 'cod_fee' => 0,
  ])->assertOk()->assertJsonPath('ai_waive_limit', '80.00');
 }

 public function test_state_builder_and_known_slots_never_reasked(): void {
  $m = $this->shop(['ai_waive_limit' => '50.00']);
  $o = $this->placeOrder(confirmed: true);
  $c = Conversation::first();
  $state = ConversationState::build($m, $c);
  $this->assertSame('ai', $state['handling_mode']);
  $this->assertSame($o->id, $state['active_order']['id']);
  $this->assertSame('1560.00', $state['active_order']['due_amount']);
  $this->assertSame('01712345678', $state['known_slots']['phone']);
  $this->assertSame('50.00', $state['pricing_policy']['ai_waive_limit']);
  // Slots merge into an empty extraction instead of being re-asked.
  $x = app(SalesConversationService::class)->prepareExtraction($m, $c,
   ['intent' => true, 'product_id' => null, 'customer_name' => null,
    'phone' => null, 'address' => null]);
  $this->assertSame('01712345678', $x['phone']);
  $this->assertStringContainsString('Dhanmondi', $x['address']);
  $this->assertSame('Rahim Uddin', $x['customer_name']);
 }

 public function test_gemini_state_prompt_and_intent_contract(): void {
  $m = $this->shop(['ai_waive_limit' => '50.00']);
  $m->gemini_api_key = 'test-key'; $m->save();
  $calls = [];
  Http::fake(function ($request) use (&$calls) {
   $calls[] = $request->data();
   $isExtract = str_contains(
    $request->data()['systemInstruction']['parts'][0]['text'], 'Extract order');
   $text = $isExtract
    ? json_encode(['intent' => false, 'product_id' => null, 'quantity' => 1,
       'customer_name' => null, 'phone' => null, 'address' => null,
       'intent_type' => 'negotiate', 'conditional_cancel' => true,
       'negotiate_kind' => 'free_delivery', 'requested_discount' => null,
       'modify_address' => null, 'modify_phone' => null,
       'modify_quantity' => null, 'response' => null])
    : 'ok';
   return Http::response(['candidates' => [['content' =>
    ['parts' => [['text' => $text]]]]]]);
  });
  $x = (new GeminiProvider)->extractOrder($m->fresh(),
   [['role' => 'user', 'body' => 'delivery free na dile cancel korbo']]);
  $this->assertSame('negotiate', $x['intent_type']);
  $this->assertTrue($x['conditional_cancel']);
  $state = ['handling_mode' => 'ai',
   'known_slots' => ['phone' => '01712345678'],
   'pricing_policy' => ['ai_waive_limit' => '50.00'],
   'active_order' => ['id' => 7, 'due_amount' => '1560.00'],
   'pending_action' => null];
  (new GeminiProvider)->reply($m->fresh(), 'total koto?', [], $state);
  $system = $calls[1]['systemInstruction']['parts'][0]['text'];
  $this->assertStringContainsString('STATE (authoritative', $system);
  $this->assertStringContainsString('01712345678', $system);
  $this->assertStringContainsString('1560.00', $system);
  $this->assertStringContainsString('never re-ask', $system);
 }
}
