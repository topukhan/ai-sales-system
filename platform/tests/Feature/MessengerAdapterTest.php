<?php
namespace Tests\Feature;
use App\Messenger\MessengerClient;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\MessengerPage;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class FakeMessengerClient implements MessengerClient {
 public array $sent = [];
 public array $options = [];
 public function sendText(string $pageId, string $psid, string $text,
  ?string $pageToken = null, array $quickReplies = []): array {
  $this->sent[] = [$pageId, $psid, $text];
  $this->options[] = $quickReplies;
  return ['message_id' => 'graph.'.count($this->sent)];
 }
 public function validatePageToken(string $pageId, string $token): array {
  return ['ok' => true, 'page_id' => $pageId, 'name' => 'Test Page',
   'error' => null];
 }
}
class MessengerAdapterTest extends TestCase {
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
 private function shop(string $pageId = '111', string $product = 'Winter Jacket'): array {
  $m = Merchant::factory()->create();
  $p = new Product(['name' => $product, 'price' => '1500.00']);
  $p->tenant_id = $m->id; $p->save();
  $page = new MessengerPage(['page_id' => $pageId, 'is_active' => true]);
  $page->tenant_id = $m->id; $page->save();
  return [$m, $page];
 }
 private function payload(string $pageId = '111', string $mid = 'mid.1',
  string $text = 'Winter Jacket price?', array $extra = []): array {
  return ['object' => 'page', 'entry' => [['id' => $pageId, 'messaging' => [[
   'sender' => ['id' => 'psid-1'], 'recipient' => ['id' => $pageId],
   'timestamp' => 1766700000000,
   'message' => array_merge(['mid' => $mid, 'text' => $text], $extra),
  ]]]]];
 }
 private function postSigned(array $payload, ?string $secret = 'secret-test') {
  $body = json_encode($payload);
  $headers = ['CONTENT_TYPE' => 'application/json'];
  if ($secret !== null) {
   $headers['HTTP_X_HUB_SIGNATURE_256'] =
    'sha256='.hash_hmac('sha256', $body, $secret);
  }
  return $this->call('POST', '/api/messenger/webhook', [], [], [], $headers, $body);
 }
 public function test_verify_handshake(): void {
  $this->get('/api/messenger/webhook?hub.mode=subscribe&hub.verify_token=verify-test&hub.challenge=abc123')
   ->assertOk()->assertSee('abc123');
  $this->get('/api/messenger/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=abc123')
   ->assertForbidden();
 }
 public function test_invalid_or_missing_signature_rejected_no_writes(): void {
  $this->shop();
  $this->postSigned($this->payload(), 'wrong-secret')->assertForbidden();
  $this->postSigned($this->payload(), null)->assertForbidden();
  $this->assertDatabaseCount('messages', 0);
  $this->assertCount(0, $this->client->sent);
 }
 public function test_signed_message_grounded_reply_sent_once_and_deduped(): void {
  [$m] = $this->shop();
  $payload = $this->payload();
  $payload['tenant_id'] = 999; // forged, ignored
  $this->postSigned($payload)->assertOk();
  $this->postSigned($payload)->assertOk(); // Meta retry, same mid
  $this->assertDatabaseCount('conversations', 1);
  $this->assertDatabaseCount('messages', 2);
  $this->assertDatabaseHas('messages', ['tenant_id' => $m->id, 'role' => 'visitor',
   'channel' => 'messenger', 'channel_message_id' => 'mid.1']);
  $this->assertDatabaseHas('messages', ['tenant_id' => $m->id, 'role' => 'assistant',
   'body' => 'Winter Jacket is available. Price: 1500.00.',
   'delivery_status' => 'sent']);
  $this->assertCount(1, $this->client->sent);
  $this->assertSame(['111', 'psid-1',
   'Winter Jacket is available. Price: 1500.00.'], $this->client->sent[0]);
  $c = Conversation::first();
  $this->assertSame('messenger', $c->channel);
  $this->assertArrayNotHasKey('channel_customer_id', $c->toArray());
 }
 public function test_echo_and_receipts_ignored(): void {
  $this->shop();
  $this->postSigned($this->payload(extra: ['is_echo' => true]))->assertOk();
  foreach (['delivery', 'read'] as $kind) {
   $p = $this->payload(mid: 'mid.'.$kind);
   $p['entry'][0]['messaging'][0][$kind] = ['mids' => ['mid.x']];
   unset($p['entry'][0]['messaging'][0]['message']);
   $this->postSigned($p)->assertOk();
  }
  $this->assertDatabaseCount('messages', 0);
  $this->assertCount(0, $this->client->sent);
 }
 public function test_page_a_event_cannot_touch_tenant_b(): void {
  [$a] = $this->shop('111', 'Winter Jacket');
  [$b] = $this->shop('222', 'Shoes');
  $this->postSigned($this->payload('111', 'mid.a', 'Shoes price?'))->assertOk();
  $this->assertDatabaseHas('messages', ['tenant_id' => $a->id, 'role' => 'visitor']);
  $this->assertDatabaseMissing('messages', ['tenant_id' => $b->id]);
  // Reply grounded in A only: B's Shoes never quoted.
  $this->assertStringNotContainsString('800', $this->client->sent[0][2]);
  $this->assertStringContainsString("couldn't find", $this->client->sent[0][2]);
  // Unknown page dropped, no reply.
  $this->postSigned($this->payload('999', 'mid.unknown'))->assertOk();
  $this->assertDatabaseCount('conversations', 1);
  $this->assertCount(1, $this->client->sent);
 }
 public function test_closed_conversation_new_inbound_opens_fresh(): void {
  $this->shop();
  $this->postSigned($this->payload())->assertOk();
  Conversation::first()->update(['status' => 'closed']);
  $this->postSigned($this->payload(mid: 'mid.2'))->assertOk();
  $this->assertDatabaseCount('conversations', 2);
  $this->assertSame('closed', Conversation::orderBy('id')->first()->status);
 }
 public function test_dashboard_config_page_id_only_tenant_scoped(): void {
  $u = User::factory()->create(); $m = Merchant::factory()->create();
  $m->users()->attach($u->id, ['role' => 'owner']);
  [, $otherPage] = $this->shop('222');
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '111', 'tenant_id' => 999, 'app_secret' => 'nope'])
   ->assertCreated()->assertJsonPath('page_id', '111')
   ->assertJsonMissingPath('app_secret');
  $this->assertDatabaseHas('messenger_pages',
   ['tenant_id' => $m->id, 'page_id' => '111']);
  // Duplicate page_id and non-numeric rejected; cross-tenant update/delete 404.
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages', ['page_id' => '111'])
   ->assertUnprocessable();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages', ['page_id' => 'abc'])
   ->assertUnprocessable();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/messenger/pages/{$otherPage->id}",
   ['is_active' => false])->assertNotFound();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->deleteJson("/messenger/pages/{$otherPage->id}")
   ->assertNotFound();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->getJson('/messenger/pages')->assertOk()
   ->assertJsonCount(1);
 }
 public function test_merchant_manual_reply_sends_via_messenger(): void {
  [$m] = $this->shop();
  $u = User::factory()->create();
  $m->users()->attach($u->id, ['role' => 'owner']);
  $this->postSigned($this->payload())->assertOk();
  $c = Conversation::first();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson("/inbox/conversations/{$c->id}/reply",
   ['body' => 'Assalamu alaikum, size available.'])->assertCreated();
  $this->assertCount(2, $this->client->sent);
  $this->assertSame('Assalamu alaikum, size available.', $this->client->sent[1][2]);
  $this->assertDatabaseHas('messages', ['role' => 'merchant',
   'channel' => 'messenger', 'delivery_status' => 'sent']);
 }
}
