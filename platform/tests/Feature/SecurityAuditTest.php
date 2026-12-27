<?php
namespace Tests\Feature;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class SecurityAuditTest extends TestCase {
 use RefreshDatabase;
 private function shop(): array {
  $m = Merchant::factory()->create();
  $p = new Product(['name'=>'Jacket','price'=>'100.00']); $p->tenant_id=$m->id; $p->save();
  $w = new Widget(['allowed_origins'=>['https://shop.example']]); $w->tenant_id=$m->id; $w->save();
  return [$m,$p,$w];
 }
 private function start(Widget $w): array {
  return $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations")->assertCreated()->json();
 }
 public function test_cors_reflects_only_allowed_origin(): void {
  [,, $w] = $this->shop();
  $this->withHeader('Origin','https://evil.example')
   ->getJson("/api/widget/{$w->public_id}/bootstrap")
   ->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');
  $this->withHeader('Origin','https://shop.example')
   ->getJson("/api/widget/{$w->public_id}/bootstrap")
   ->assertOk()->assertHeader('Access-Control-Allow-Origin','https://shop.example');
  $this->call('OPTIONS',"/api/widget/{$w->public_id}/bootstrap",[],[],[],
   ['HTTP_ORIGIN'=>'https://evil.example'])
   ->assertHeaderMissing('Access-Control-Allow-Origin');
 }
 public function test_visitor_cannot_message_closed_conversation(): void {
  [,, $w] = $this->shop(); $s = $this->start($w);
  Conversation::find($s['conversation_id'])->update(['status'=>'closed']);
  $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages",
    ['visitor_token'=>$s['visitor_token'],'client_message_id'=>'c1','body'=>'hi'])
   ->assertUnprocessable();
  $this->assertDatabaseCount('messages',0);
  $this->assertSame('closed',Conversation::find($s['conversation_id'])->status);
 }
 public function test_product_policy_uses_current_merchant_context(): void {
  $u = User::factory()->create();
  $a = Merchant::factory()->create(); $b = Merchant::factory()->create();
  $a->users()->attach($u->id,['role'=>'owner']);
  $b->users()->attach($u->id,['role'=>'owner']);
  $p = new Product(['name'=>'B item','price'=>'5.00']); $p->tenant_id=$b->id; $p->save();
  // Explicit merchant A context cannot reach B's product; missing session also fails closed (403).
  $this->actingAs($u)->getJson("/products/{$p->id}")->assertForbidden();
  $this->actingAs($u)->withSession(['current_merchant_id'=>$a->id])->getJson("/products/{$p->id}")->assertForbidden();
  $this->actingAs($u)->withSession(['current_merchant_id'=>$a->id])->deleteJson("/products/{$p->id}")->assertForbidden();
  $this->assertDatabaseHas('products',['id'=>$p->id]);
 }
 public function test_ai_failure_audit_has_no_provider_message(): void {
  [,, $w] = $this->shop(); $s = $this->start($w);
  $this->app->bind(\App\Ai\AiProvider::class, fn () => new class implements \App\Ai\AiProvider {
   public function reply(Merchant $m,string $msg,array $history = [], array $state = []): string {
    throw new \RuntimeException('failed https://example.test/?key=SECRETKEY');
   }
  });
  $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages",
    ['visitor_token'=>$s['visitor_token'],'client_message_id'=>'f1','body'=>'Jacket er dam koto?'])
   ->assertStatus(202);
  $meta = json_encode(AuditLog::where('event','ai.failed')->first()->metadata);
  $this->assertStringNotContainsString('SECRETKEY',$meta);
 }
}
