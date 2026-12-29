<?php
namespace Tests\Feature;
use App\Ai\GeminiProvider;
use App\Messenger\GraphMessengerClient;
use App\Messenger\MessengerClient;
use App\Models\Merchant;
use App\Models\MessengerPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
class MerchantSecretsTest extends TestCase {
 use RefreshDatabase;
 protected function setUp(): void {
  parent::setUp();
  // Token validation faked as valid; rejection paths are covered in
  // MessengerTokenValidationTest.
  $this->app->instance(MessengerClient::class, new class implements MessengerClient {
   public function sendText(string $pageId, string $psid, string $text,
    ?string $pageToken = null, array $quickReplies = []): array { return ['message_id' => 'm.1']; }
   public function validatePageToken(string $pageId, string $token): array {
    return ['ok' => true, 'page_id' => $pageId, 'name' => 'Test Page',
     'error' => null];
   }
  });
 }
 private function owner(): array {
  $u = User::factory()->create(); $m = Merchant::factory()->create();
  $m->users()->attach($u->id, ['role' => 'owner']);
  return [$u, $m];
 }
 public function test_page_token_encrypted_at_rest_never_returned_rotate_remove(): void {
  [$u, $m] = $this->owner();
  $token = 'EAAB-page-token-1234567890';
  $res = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '111', 'page_access_token' => $token])
   ->assertCreated()->assertJsonPath('has_token', true)
   ->assertJsonMissingPath('page_access_token');
  $this->assertStringNotContainsString($token, $res->getContent());
  $raw = DB::table('messenger_pages')->where('page_id', '111')
   ->value('page_access_token');
  $this->assertNotSame($token, $raw);
  $this->assertStringNotContainsString($token, (string) $raw);
  $page = MessengerPage::where('page_id', '111')->first();
  $this->assertSame($token, $page->page_access_token); // decrypts via cast
  $this->assertArrayNotHasKey('page_access_token', $page->toArray());
  // Rotate, then remove; status only in every response.
  $new = 'EAAB-rotated-token-0987654321';
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/messenger/pages/{$page->id}",
   ['page_access_token' => $new])->assertOk()
   ->assertJsonPath('has_token', true)
   ->assertJsonMissingPath('page_access_token');
  $this->assertSame($new, $page->fresh()->page_access_token);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/messenger/pages/{$page->id}",
   ['page_access_token' => null])->assertOk()
   ->assertJsonPath('has_token', false);
  $this->assertNull($page->fresh()->page_access_token);
  // Short token rejected.
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/messenger/pages/{$page->id}",
   ['page_access_token' => 'short'])->assertUnprocessable();
 }
 public function test_cross_tenant_cannot_rotate_or_read_token_status(): void {
  [$u] = $this->owner();
  [, $other] = $this->owner();
  $page = new MessengerPage(['page_id' => '222', 'is_active' => true]);
  $page->tenant_id = $other->id;
  $page->page_access_token = 'EAAB-other-token-1234567890';
  $page->save();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/messenger/pages/{$page->id}",
   ['page_access_token' => 'EAAB-attacker-token-12345'])->assertNotFound();
  $this->assertSame('EAAB-other-token-1234567890',
   $page->fresh()->page_access_token);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->getJson('/messenger/pages')->assertOk()
   ->assertJsonCount(0);
 }
 public function test_graph_send_uses_page_token_then_env_fallback(): void {
  config(['messenger.page_access_token' => 'env-fallback-token',
   'messenger.graph_base_url' => 'https://graph.example.test',
   'messenger.graph_version' => 'v21.0']);
  Http::fake(['*' => Http::response(['message_id' => 'm.1'], 200)]);
  $client = new GraphMessengerClient;
  $client->sendText('111', 'psid', 'hi', 'merchant-page-token');
  $client->sendText('111', 'psid', 'hi'); // migration fallback
  $auth = [];
  Http::assertSent(function ($req) use (&$auth) {
   $auth[] = $req->header('Authorization')[0] ?? '';
   return true;
  });
  $this->assertSame(['Bearer merchant-page-token',
   'Bearer env-fallback-token'], $auth);
 }
 public function test_gemini_byok_encrypted_overrides_platform_and_removable(): void {
  [$u, $m] = $this->owner();
  config(['ai.gemini.key' => 'platform-key-1234567890',
   'ai.gemini.model' => 'gemini-test']);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->getJson('/ai/key')->assertOk()
   ->assertJsonPath('has_key', false)
   ->assertJsonPath('platform_fallback', true);
  $key = 'AIza-merchant-key-1234567890';
  $res = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->putJson('/ai/key', ['gemini_api_key' => $key])
   ->assertOk()->assertJsonPath('has_key', true)
   ->assertJsonMissingPath('gemini_api_key');
  $this->assertStringNotContainsString($key, $res->getContent());
  $raw = DB::table('merchants')->where('id', $m->id)->value('gemini_api_key');
  $this->assertStringNotContainsString($key, (string) $raw);
  $this->assertArrayNotHasKey('gemini_api_key', $m->fresh()->toArray());
  // Provider sends merchant key, not platform.
  Http::fake(['*' => Http::response(
   ['candidates' => [['content' => ['parts' => [['text' => 'ok']]]]]], 200)]);
  $this->assertSame('ok', (new GeminiProvider)->reply($m->fresh(), 'hi'));
  Http::assertSent(fn ($req) =>
   ($req->header('x-goog-api-key')[0] ?? '') === $key);
  // Remove -> platform fallback again.
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->deleteJson('/ai/key')->assertOk()
   ->assertJsonPath('has_key', false);
  Http::fake(['*' => Http::response(
   ['candidates' => [['content' => ['parts' => [['text' => 'ok2']]]]]], 200)]);
  (new GeminiProvider)->reply($m->fresh(), 'hi');
  Http::assertSent(fn ($req) =>
   ($req->header('x-goog-api-key')[0] ?? '') === 'platform-key-1234567890');
 }
}
