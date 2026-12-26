<?php
namespace Tests\Feature;
use App\Ai\GeminiProvider;
use App\Messenger\MessengerClient;
use App\Models\Merchant;
use App\Models\MessengerPage;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
// Multi-turn Messenger order capture: history remembered, fields given
// across messages are never re-asked, backend validates/authorizes,
// order created once with pricing/COD snapshot.
class MessengerOrderCaptureTest extends TestCase {
 use RefreshDatabase;
 private FakeMessengerClient $client;
 protected function setUp(): void {
  parent::setUp();
  config(['messenger.verify_token' => 'verify-test',
   'messenger.app_secret' => 'secret-test',
   'messenger.page_access_token' => 'token-test']);
  $this->client = new FakeMessengerClient;
  $this->app->instance(MessengerClient::class, $this->client);
 }
 private function shop(array $merchantAttrs = [], string $availability = 'in_stock'): array {
  $m = Merchant::factory()->create(array_merge(
   ['delivery_charge' => '60.00', 'cod_enabled' => true, 'cod_fee' => '0.00'],
   $merchantAttrs));
  $p = new Product(['name' => 'Winter Jacket', 'price' => '1500.00',
   'availability_status' => $availability]);
  $p->tenant_id = $m->id; $p->save();
  $page = new MessengerPage(['page_id' => '111', 'is_active' => true]);
  $page->tenant_id = $m->id; $page->save();
  return [$m, $p];
 }
 private function send(string $mid, string $text): void {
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
 public function test_bangla_multi_turn_order_created_once_with_cod_total(): void {
  $this->shop();
  $this->send('m1', 'Winter Jacket টা নিতে চাই');
  $this->assertStringContainsString('নাম', $this->lastReply());
  $this->assertDatabaseCount('orders', 0);
  $this->send('m2', 'নাম: Rahim Uddin');
  // Only phone + address asked now; name/product not re-asked.
  $this->assertStringContainsString('মোবাইল', $this->lastReply());
  $this->assertStringNotContainsString('আপনার নাম', $this->lastReply());
  $this->send('m3', '01712345678');
  $this->assertStringContainsString('ঠিকানা', $this->lastReply());
  $this->assertStringNotContainsString('মোবাইল নম্বর', $this->lastReply());
  $this->send('m4', 'ঠিকানা: House 5, Road 2, Dhanmondi, Dhaka');
  $reply = $this->lastReply();
  $this->assertStringContainsString('অর্ডার confirm', $reply);
  $this->assertStringContainsString('1560.00', $reply); // 1500 + 60 delivery, COD
  $this->assertStringContainsString('COD', $reply);
  $this->assertDatabaseCount('orders', 1);
  $o = Order::with('items')->first();
  $this->assertSame('Rahim Uddin', $o->customer_name);
  $this->assertSame('01712345678', $o->customer_phone);
  $this->assertStringContainsString('Dhanmondi', $o->delivery_address);
  $this->assertSame('cod', $o->payment_method);
  $this->assertSame('1560.00', (string) $o->grand_total);
  $this->assertSame('1560.00', (string) $o->due_amount);
  $this->assertNotNull($o->customer_confirmed_at);
  $this->assertSame('Winter Jacket', $o->items[0]->name);
  // Customer repeats/confirms: no duplicate order.
  $this->send('m5', 'confirm');
  $this->assertDatabaseCount('orders', 1);
  $this->assertStringContainsString('আগেই নেওয়া', $this->lastReply());
  // Meta retry of same mid: still one order, no extra send.
  $sent = count($this->client->sent);
  $this->send('m4', 'ঠিকানা: House 5, Road 2, Dhanmondi, Dhaka');
  $this->assertDatabaseCount('orders', 1);
  $this->assertCount($sent, $this->client->sent);
 }
 public function test_english_single_message_order_with_quantity_and_cod_fee(): void {
  $this->shop(['cod_fee' => '20.00']);
  $this->send('m1', "I want to order 2 Winter Jacket\nName: Sara Khan\n"
   ."Phone: +8801812345678\nAddress: Block C, Bashundhara, Dhaka 1229");
  $this->assertDatabaseCount('orders', 1);
  $o = Order::with('items')->first();
  $this->assertSame(2, $o->items[0]->quantity);
  $this->assertSame('01812345678', $o->customer_phone);
  // 2*1500 + 60 delivery + 20 COD fee
  $this->assertSame('3080.00', (string) $o->grand_total);
  $this->assertStringContainsString('3080.00', $this->lastReply());
 }
 public function test_missing_fields_ask_only_missing_banglish(): void {
  $this->shop();
  $this->send('m1', 'Winter Jacket kinbo, nam: Topu, thikana: Board Bazar, Gazipur');
  $reply = $this->lastReply();
  $this->assertStringContainsString('mobile number', $reply);
  $this->assertStringNotContainsString('apnar nam', $reply);
  $this->assertStringNotContainsString('delivery address', $reply);
  $this->assertDatabaseCount('orders', 0);
  $this->send('m2', '01912345678');
  $this->assertDatabaseCount('orders', 1);
 }
 public function test_out_of_stock_no_order_clear_reply(): void {
  $this->shop([], 'out_of_stock');
  $this->send('m1', "Winter Jacket order korte chai\nNam: Rahim\n"
   ."01712345678\nThikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertDatabaseCount('orders', 0);
  $this->assertStringContainsString('out of stock', $this->lastReply());
 }
 public function test_invalid_phone_not_accepted(): void {
  $this->shop();
  $this->send('m1', "Winter Jacket নিতে চাই\nনাম: Rahim\n012345\n"
   ."ঠিকানা: House 5, Road 2, Dhanmondi, Dhaka");
  $this->assertDatabaseCount('orders', 0);
  $this->assertStringContainsString('মোবাইল', $this->lastReply());
 }
 public function test_no_intent_no_order_history_followup_answered(): void {
  $this->shop();
  $this->send('m1', 'Winter Jacket ache?');
  $this->assertStringContainsString('1500.00', $this->lastReply());
  $this->send('m2', 'dam koto?');
  // History remembered: follow-up resolves to Winter Jacket.
  $this->assertStringContainsString('Winter Jacket', $this->lastReply());
  $this->assertDatabaseCount('orders', 0);
 }
 public function test_gemini_history_and_extraction_contract(): void {
  [$m, $p] = $this->shop();
  $m->gemini_api_key = 'test-key'; $m->save();
  $calls = [];
  Http::fake(function ($request) use (&$calls) {
   $calls[] = $request->data();
   $isExtract = str_contains(
    $request->data()['systemInstruction']['parts'][0]['text'], 'Extract order');
   $text = $isExtract
    ? json_encode(['intent' => true, 'product_id' => $GLOBALS['pid'] ?? null,
       'quantity' => 1, 'customer_name' => 'Rahim',
       'phone' => '01712345678', 'address' => 'House 5, Dhanmondi, Dhaka'])
    : 'Winter Jacket available ache.';
   return Http::response(['candidates' => [['content' =>
    ['parts' => [['text' => $text]]]]]]);
  });
  $GLOBALS['pid'] = $p->id;
  $history = [['role' => 'user', 'body' => 'Winter Jacket nibo'],
   ['role' => 'model', 'body' => 'Nam, number, thikana din'],
   ['role' => 'user', 'body' => 'Rahim, 01712345678, House 5 Dhanmondi Dhaka']];
  $x = (new GeminiProvider)->extractOrder($m->fresh(), $history);
  $this->assertTrue($x['intent']);
  $this->assertSame($p->id, $x['product_id']);
  $reply = (new GeminiProvider)->reply($m->fresh(), 'dam koto?', $history);
  $this->assertSame('Winter Jacket available ache.', $reply);
  // History sent as multi-turn contents, system says never re-ask.
  $contents = $calls[1]['contents'];
  $this->assertGreaterThanOrEqual(3, count($contents));
  $this->assertStringContainsString('NEVER ask again',
   $calls[1]['systemInstruction']['parts'][0]['text']);
  unset($GLOBALS['pid']);
 }
}
