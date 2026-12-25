<?php
namespace Tests\Feature;
use App\Messenger\GraphMessengerClient;
use App\Messenger\MessengerClient;
use App\Models\Merchant;
use App\Models\MessengerPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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
   Http::response(['id' => '674860299054709', 'name' => 'Kawai ne anata'], 200)]);
  $this->actingAs($u)->postJson('/messenger/pages',
   ['page_id' => '674860299054709',
    'page_access_token' => 'EAAB-valid-page-token-123456'])
   ->assertCreated()->assertJsonPath('has_token', true);
  Http::assertSent(fn ($req) => $req->method() === 'GET'
   && str_contains($req->url(), '/v21.0/674860299054709')
   && str_contains($req->url(), 'fields=id%2Cname')
   && ($req->header('Authorization')[0] ?? '')
     === 'Bearer EAAB-valid-page-token-123456');
 }
 public function test_token_for_other_page_rejected_nothing_saved(): void {
  $u = $this->owner();
  // Graph answers with the token's real page, not the entered page_id.
  $this->fakeGraph(['graph.example.test/*' =>
   Http::response(['id' => '674860299054709', 'name' => 'Kawai ne anata'], 200)]);
  $res = $this->actingAs($u)->postJson('/messenger/pages',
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
  $m = $u->currentMerchant();
  $page = new MessengerPage(['page_id' => '111', 'is_active' => true]);
  $page->tenant_id = $m->id;
  $page->page_access_token = 'EAAB-old-token-1234567890';
  $page->save();
  $res = $this->actingAs($u)->patchJson("/messenger/pages/{$page->id}",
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
  $this->actingAs($u)->postJson('/messenger/pages',
   ['page_id' => '111',
    'page_access_token' => 'EAAB-valid-page-token-123456'])
   ->assertUnprocessable()
   ->assertJsonValidationErrors('page_access_token');
  $this->assertDatabaseCount('messenger_pages', 0);
 }
 public function test_page_without_token_still_connects(): void {
  $u = $this->owner();
  Http::fake(); Http::preventStrayRequests();
  $this->actingAs($u)->postJson('/messenger/pages', ['page_id' => '111'])
   ->assertCreated()->assertJsonPath('has_token', false);
 }
}
