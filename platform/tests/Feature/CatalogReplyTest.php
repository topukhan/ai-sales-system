<?php
namespace Tests\Feature;
use App\Messenger\MessengerClient;
use App\Models\Merchant;
use App\Models\MessengerPage;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class CatalogReplyTest extends TestCase {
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
 private function shop(int $products = 8): Merchant {
  $m = Merchant::factory()->create(['cod_enabled' => true]);
  for ($i = 1; $i <= $products; $i++) {
   $p = new Product(['name' => "Product {$i}", 'price' => (100 * $i).'.00',
    'availability_status' => $i === 2 ? 'out_of_stock' : 'in_stock']);
   $p->tenant_id = $m->id; $p->save();
  }
  $page = new MessengerPage(['page_id' => '111', 'is_active' => true]);
  $page->tenant_id = $m->id; $page->save();
  return $m;
 }
 private function send(string $text): void {
  $payload = ['object' => 'page', 'entry' => [['id' => '111', 'messaging' => [[
   'sender' => ['id' => 'psid-1'], 'recipient' => ['id' => '111'],
   'message' => ['mid' => 'm'.(++$this->seq), 'text' => $text]]]]]];
  $body = json_encode($payload);
  $this->call('POST', '/api/messenger/webhook', [], [], [],
   ['CONTENT_TYPE' => 'application/json',
    'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secret-test')],
   $body)->assertOk();
 }
 private function lastReply(): string {
  return $this->client->sent[count($this->client->sent) - 1][2];
 }
 public function test_catalog_max5_numbered_prices_no_slot_ask(): void {
  $this->shop();
  $this->send('Gimme catalog');
  $r = $this->lastReply();
  $this->assertStringContainsString('1. Product 1 — 100.00 (In stock)', $r);
  $this->assertStringContainsString('5. Product 6 — 600.00', $r);
  $this->assertStringNotContainsString('Product 2', $r); // out of stock hidden
  $this->assertStringNotContainsString('Product 7', $r);
  $this->assertStringContainsString('What type of product', $r);
  $this->assertStringContainsString('"more"', $r);
  $this->assertStringNotContainsString('mobile number', $r);
  $this->assertSame(0, Order::count());
  $this->send('more');
  $r = $this->lastReply();
  $this->assertStringContainsString('6. Product 7 — 700.00', $r);
  $this->assertStringContainsString('7. Product 8 — 800.00', $r);
  $this->assertContains('More', $this->client->options[0]);
 }
 public function test_messy_complaint_apologizes_clean_list(): void {
  $this->shop(3);
  $this->send('Messy way you r showing');
  $r = $this->lastReply();
  $this->assertStringContainsString('Sorry about that', $r);
  $this->assertStringContainsString('1. Product 1 — 100.00', $r);
  $this->assertStringNotContainsString('Available:', $r);
 }
 public function test_catalog_after_order_history_no_slot_prompt(): void {
  $this->shop(3);
  $this->send("Product 1 order korte chai\nNam: Rahim Uddin\n01712345678\n"
   ."Thikana: House 5, Road 2, Dhanmondi, Dhaka");
  $this->send('Gimme catalog');
  $r = $this->lastReply();
  $this->assertStringContainsString('Here is our catalog:', $r);
  $this->assertStringNotContainsString('shudhu eta lagbe', $r);
 }
 public function test_order_slot_prompt_never_dumps_all_names(): void {
  $this->shop(8);
  $this->send('order korte chai');
  $r = $this->lastReply();
  $this->assertStringNotContainsString('Product 1', $r);
  $this->assertStringContainsString('Kon dhoroner product', $r);
 }
 public function test_31_plus_asks_narrow_first_then_budget_and_search(): void {
  $this->shop(35);
  $this->send('Gimme catalog');
  $r = $this->lastReply();
  $this->assertStringContainsString('34 products', $r); // 1 out of stock hidden
  $this->assertStringContainsString('Bestsellers', $r);
  $this->assertStringNotContainsString('1. Product 1', $r);
  $this->assertSame(['Bestseller', 'Budget', 'Search'],
   $this->client->options[count($this->client->options) - 1]);
  $this->send('budget 300');
  $r = $this->lastReply();
  $this->assertStringContainsString('1. Product 1 — 100.00', $r);
  $this->assertStringNotContainsString('Product 4', $r);
 }
 public function test_31_plus_search_free_text(): void {
  $m = $this->shop(0);
  for ($i = 1; $i <= 34; $i++) {
   $p = new Product(['name' => $i <= 3 ? "Soap Bar {$i}" : "Item {$i}",
    'price' => '200.00']);
   $p->tenant_id = $m->id; $p->save();
  }
  $this->send('catalog');
  $this->send('soap');
  $r = $this->lastReply();
  $this->assertStringContainsString('Soap Bar 1', $r);
  $this->assertStringNotContainsString('Item 4', $r);
 }
}
