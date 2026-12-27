<?php
namespace Tests\Feature;
use App\Messenger\GraphMessengerClient;
use App\Messenger\MessengerClient;
use App\Models\Merchant;
use App\Models\MessengerPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
// A token is saved only after Graph confirms it belongs to the entered
// page_id, so "Token saved" can never green-light a wrong Page ID.
class MessengerTokenValidationTest extends TestCase {
 use RefreshDatabase;
 private function owner(): User {
  $u = User::factory()->create(); $m = Merchant::factory()->create();
  $m->users()->attach($u->id, ['role' => 'owner']);
  return $u;
 }
 private function fakeGraph(array $map): void {
  config(['messenger.graph_base_url' => 'https://graph.example.test',
   'messenger.graph_version' => 'v21.0']);
  Http::fake($map);
  $this->app->instance(MessengerClient::class, new GraphMessengerClient);
 }
 public function test_valid_token_for_page_is_saved(): void {
  $u = $this->owner();
  $this->fakeGraph(['graph.example.test/*' =>
   Http::response(['id' => '674860299054709'], 200)]);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '674860299054709',
    'page_access_token' => 'EAAB-valid-page-token-123456'])
   ->assertCreated()->assertJsonPath('has_token', true);
  // fields=id only: fields=name is Graph error 100 for page tokens (v25).
  Http::assertSent(fn ($req) => $req->method() === 'GET'
   && str_contains($req->url(), '/v21.0/me')
   && str_contains($req->url(), 'fields=id')
   && !str_contains($req->url(), 'name')
   && ($req->header('Authorization')[0] ?? '')
     === 'Bearer EAAB-valid-page-token-123456');
 }
 public function test_token_for_other_page_rejected_nothing_saved(): void {
  $u = $this->owner();
  // Graph answers with the token's real page, not the entered page_id.
  $this->fakeGraph(['graph.example.test/*' =>
   Http::response(['id' => '674860299054709', 'name' => 'Kawai ne anata'], 200)]);
  $res = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '1496312671926073',
    'page_access_token' => 'EAAB-valid-page-token-123456'])
   ->assertUnprocessable()
   ->assertJsonValidationErrors('page_access_token');
  $this->assertStringContainsString('different Facebook Page',
   $res->json('errors.page_access_token.0'));
  $this->assertDatabaseCount('messenger_pages', 0);
 }
 public function test_invalid_token_rejected_on_rotate_keeps_old(): void {
  $u = $this->owner();
  $this->fakeGraph(['graph.example.test/*' =>
   Http::response(['error' => ['message' => 'Invalid OAuth access token']], 400)]);
  $m = $u->merchants()->firstOrFail();
  $page = new MessengerPage(['page_id' => '111', 'is_active' => true]);
  $page->tenant_id = $m->id;
  $page->page_access_token = 'EAAB-old-token-1234567890';
  $page->save();
  $res = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/messenger/pages/{$page->id}",
   ['page_access_token' => 'EAAB-invalid-token-123456'])
   ->assertUnprocessable()
   ->assertJsonValidationErrors('page_access_token');
  $this->assertStringContainsString('Facebook rejected this token',
   $res->json('errors.page_access_token.0'));
  $this->assertSame('EAAB-old-token-1234567890',
   $page->fresh()->page_access_token);
 }
 public function test_graph_unavailable_rejected_nothing_saved(): void {
  $u = $this->owner();
  $this->fakeGraph(['graph.example.test/*' => Http::response([], 500)]);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '111',
    'page_access_token' => 'EAAB-valid-page-token-123456'])
   ->assertUnprocessable()
   ->assertJsonValidationErrors('page_access_token');
  $this->assertDatabaseCount('messenger_pages', 0);
 }
 public function test_failure_logs_only_safe_diagnostics_and_sends_proof(): void {
  $u = $this->owner();
  config(['messenger.app_secret' => 'test-app-secret']);
  Log::spy();
  $this->fakeGraph(['graph.example.test/*' => Http::response(
   ['error' => ['message' => 'secret-echo EAAB-invalid-token-123456',
    'type' => 'OAuthException', 'code' => 190, 'error_subcode' => 467]], 400)]);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '111', 'page_access_token' => 'EAAB-invalid-token-123456'])
   ->assertUnprocessable();
  Log::shouldHaveReceived('warning')->once()->withArgs(
   fn ($msg, $ctx) => $msg === 'messenger.graph_failure'
    && $ctx['http_status'] === 400 && $ctx['error_code'] === 190
    && $ctx['error_subcode'] === 467
    && $ctx['error_type'] === 'OAuthException'
    && !str_contains(json_encode($ctx), 'EAAB')
    && !str_contains(json_encode($ctx), 'secret-echo'));
  Http::assertSent(fn ($req) => str_contains($req->url(),
   'appsecret_proof='.hash_hmac('sha256',
    'EAAB-invalid-token-123456', 'test-app-secret')));
 }
 // With platform app credentials, validation uses debug_token: validity,
 // PAGE type, profile_id and pages_messaging scope all checked.
 private function fakeDebugToken(array $data): void {
  config(['messenger.app_id' => '999888',
   'messenger.app_secret' => 'test-app-secret']);
  $this->fakeGraph(['graph.example.test/*' =>
   Http::response(['data' => $data], 200)]);
 }
 private function debugData(array $over = []): array {
  return $over + ['app_id' => '999888', 'type' => 'PAGE',
   'is_valid' => true, 'profile_id' => '674860299054709',
   'scopes' => ['pages_messaging', 'pages_manage_metadata']];
 }
 public function test_debug_token_valid_page_token_is_saved(): void {
  $u = $this->owner();
  $this->fakeDebugToken($this->debugData());
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '674860299054709',
    'page_access_token' => 'EAAB-valid-page-token-123456'])
   ->assertCreated()->assertJsonPath('has_token', true);
  Http::assertSent(fn ($req) => $req->method() === 'GET'
   && str_contains($req->url(), '/v21.0/debug_token')
   && str_contains($req->url(), 'input_token=EAAB-valid-page-token-123456')
   && str_contains($req->url(), 'access_token=999888%7Ctest-app-secret'));
 }
 public function test_debug_token_other_page_rejected(): void {
  $u = $this->owner();
  $this->fakeDebugToken($this->debugData(
   ['profile_id' => '1496312671926073']));
  $res = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '674860299054709',
    'page_access_token' => 'EAAB-valid-page-token-123456'])
   ->assertUnprocessable()->assertJsonValidationErrors('page_access_token');
  $this->assertStringContainsString('different Facebook Page',
   $res->json('errors.page_access_token.0'));
  $this->assertDatabaseCount('messenger_pages', 0);
 }
 public function test_debug_token_user_token_rejected(): void {
  $u = $this->owner();
  $this->fakeDebugToken($this->debugData(
   ['type' => 'USER', 'profile_id' => null,
    'scopes' => ['pages_messaging']]));
  $res = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '674860299054709',
    'page_access_token' => 'EAAB-user-token-1234567890'])
   ->assertUnprocessable()->assertJsonValidationErrors('page_access_token');
  $this->assertStringContainsString('not a Page access token',
   $res->json('errors.page_access_token.0'));
  $this->assertDatabaseCount('messenger_pages', 0);
 }
 public function test_debug_token_invalid_rejected(): void {
  $u = $this->owner();
  $this->fakeDebugToken($this->debugData(['is_valid' => false,
   'error' => ['code' => 190, 'message' => 'Invalid OAuth access token']]));
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '674860299054709',
    'page_access_token' => 'EAAB-invalid-token-123456'])
   ->assertUnprocessable()->assertJsonValidationErrors('page_access_token');
  $this->assertDatabaseCount('messenger_pages', 0);
 }
 public function test_debug_token_missing_scope_rejected(): void {
  $u = $this->owner();
  $this->fakeDebugToken($this->debugData(['scopes' => ['public_profile']]));
  $res = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '674860299054709',
    'page_access_token' => 'EAAB-valid-page-token-123456'])
   ->assertUnprocessable()->assertJsonValidationErrors('page_access_token');
  $this->assertStringContainsString('pages_messaging',
   $res->json('errors.page_access_token.0'));
  $this->assertDatabaseCount('messenger_pages', 0);
 }
 public function test_debug_token_wrong_app_rejected(): void {
  $u = $this->owner();
  $this->fakeDebugToken($this->debugData(['app_id' => '111222']));
  $res = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages',
   ['page_id' => '674860299054709',
    'page_access_token' => 'EAAB-valid-page-token-123456'])
   ->assertUnprocessable()->assertJsonValidationErrors('page_access_token');
  $this->assertStringContainsString('different Meta app',
   $res->json('errors.page_access_token.0'));
  $this->assertDatabaseCount('messenger_pages', 0);
 }
 public function test_page_without_token_still_connects(): void {
  $u = $this->owner();
  Http::fake(); Http::preventStrayRequests();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/messenger/pages', ['page_id' => '111'])
   ->assertCreated()->assertJsonPath('has_token', false);
 }
}
