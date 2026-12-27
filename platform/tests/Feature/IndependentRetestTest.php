<?php
namespace Tests\Feature;
use App\Ai\AiProvider;
use App\Ai\GeminiProvider;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;
// Independent retest of the 2026-12-25 audit P1 fixes + AI outage resilience.
// Written by a different agent than the fixer (reviewer gate).
class IndependentRetestTest extends TestCase {
 use RefreshDatabase;
 private function shop(): array {
  $u = User::factory()->create(); $m = Merchant::factory()->create();
  $m->users()->attach($u->id,['role'=>'owner']);
  $p = new Product(['name'=>'Jacket','price'=>'100.00']); $p->tenant_id=$m->id; $p->save();
  $w = new Widget(['allowed_origins'=>['https://shop.example']]); $w->tenant_id=$m->id; $w->save();
  return [$u,$m,$p,$w];
 }
 private function start(Widget $w): array {
  return $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations")->assertCreated()->json();
 }
 // P1-2: key in header, never in URL.
 public function test_gemini_key_sent_as_header_not_url(): void {
  [, $m] = $this->shop();
  config(['ai.gemini.key'=>'TESTKEY123','ai.gemini.model'=>'test-model']);
  Http::fake(['*' => Http::response(
   ['candidates'=>[['content'=>['parts'=>[['text'=>'ok']]]]]],200)]);
  $this->assertSame('ok',(new GeminiProvider)->reply($m,'hi'));
  Http::assertSent(fn ($req) =>
   $req->hasHeader('x-goog-api-key','TESTKEY123')
   && !str_contains($req->url(),'TESTKEY123')
   && !str_contains($req->url(),'key='));
 }
 // P1-6a: price cap.
 public function test_product_price_capped(): void {
  [$u] = $this->shop();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/products',['name'=>'X','price'=>100000001])
   ->assertUnprocessable()->assertJsonValidationErrors('price');
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/products',['name'=>'X','price'=>100000000])
   ->assertCreated();
 }
 // P1-6b: inbox detail capped at latest 200, oldest dropped, order kept.
 public function test_inbox_detail_caps_messages_at_200(): void {
  [$u,$m,,$w] = $this->shop(); $s = $this->start($w);
  $c = Conversation::find($s['conversation_id']);
  for ($i=1;$i<=205;$i++)
   Message::create(['tenant_id'=>$m->id,'conversation_id'=>$c->id,
    'role'=>'visitor','body'=>"m$i"]);
  $res = $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->getJson("/inbox/conversations/{$c->id}")
   ->assertOk()->json();
  $this->assertCount(200,$res['messages']);
  $this->assertSame('m6',$res['messages'][0]['body']);
  $this->assertSame('m205',$res['messages'][199]['body']);
 }
 // AI outage: message persisted, merchant manual reply works during outage,
 // retry after recovery yields exactly one AI reply, no duplicate order.
 public function test_ai_outage_manual_reply_and_no_duplicates_on_retry(): void {
  [$u,,$p,$w] = $this->shop(); $s = $this->start($w);
  $url = "/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages";
  $payload = ['visitor_token'=>$s['visitor_token'],'client_message_id'=>'o1','body'=>'Jacket?'];
  $this->app->bind(AiProvider::class,fn () => new class implements AiProvider {
   public function reply(Merchant $m,string $msg,array $history = [], array $state = []): string { throw new RuntimeException('down'); }});
  $this->withHeader('Origin','https://shop.example')->postJson($url,$payload)
   ->assertStatus(202);
  $this->assertDatabaseCount('messages',1); // visitor message not lost
  // Merchant can still reply manually while AI is down.
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())
   ->postJson("/inbox/conversations/{$s['conversation_id']}/reply",['body'=>'Manual help'])
   ->assertCreated();
  // Order proposal during outage, duplicated submit -> one order.
  $order = ['visitor_token'=>$s['visitor_token'],'idempotency_key'=>'ord1',
   'items'=>[['product_id'=>$p->id,'quantity'=>1]]];
  $ourl = "/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/orders";
  $this->withHeader('Origin','https://shop.example')->postJson($ourl,$order);
  $this->withHeader('Origin','https://shop.example')->postJson($ourl,$order);
  $this->assertDatabaseCount('orders',1);
  // AI recovers; retrying the same client_message_id adds exactly one reply.
  $this->app->bind(AiProvider::class,fn () => new \App\Ai\FakeProvider);
  $this->withHeader('Origin','https://shop.example')->postJson($url,$payload)->assertOk();
  $this->withHeader('Origin','https://shop.example')->postJson($url,$payload)
   ->assertOk()->assertJsonPath('duplicate',true);
  $this->assertSame(1,Message::where('role','assistant')->count());
  $this->assertSame(1,Message::where('role','merchant')->count());
 }
 // Observability: health endpoint answers without auth.
 public function test_health_endpoint_ok(): void {
  $this->get('/up')->assertOk();
 }
}
