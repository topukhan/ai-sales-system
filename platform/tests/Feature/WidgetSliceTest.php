<?php
namespace Tests\Feature;
use App\Ai\AiProvider;
use App\Models\Merchant;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;
class WidgetSliceTest extends TestCase {
 use RefreshDatabase;
 private function shop(string $product='Winter Jacket',string $price='1500.00'): array {
  $m = Merchant::factory()->create();
  $p = new Product(['name'=>$product,'price'=>$price]); $p->tenant_id=$m->id; $p->save();
  $w = new Widget(['allowed_origins'=>['https://shop.example']]); $w->tenant_id=$m->id; $w->save();
  return [$m,$w];
 }
 private function start(Widget $w): array {
  return $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations")->assertCreated()->json();
 }
 public function test_unapproved_origin_denied(): void {
  [, $w] = $this->shop();
  $this->withHeader('Origin','https://evil.example')
   ->getJson("/api/widget/{$w->public_id}/bootstrap")->assertForbidden();
  $this->withHeader('Origin','https://shop.example')
   ->getJson("/api/widget/{$w->public_id}/bootstrap")->assertOk();
 }
 public function test_merchant_creates_widget(): void {
  $u = User::factory()->create(); $m = Merchant::factory()->create();
  $m->users()->attach($u->id,['role'=>'owner']);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/widgets',['allowed_origins'=>['https://shop.example']])
   ->assertCreated()->assertJsonStructure(['public_id']);
 }
 public function test_grounded_reply_and_unknown_not_invented(): void {
  [, $w] = $this->shop(); $s = $this->start($w);
  $url = "/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages";
  $h = ['Origin'=>'https://shop.example'];
  $this->withHeaders($h)->postJson($url,['visitor_token'=>$s['visitor_token'],
   'client_message_id'=>'m1','body'=>'Winter Jacket price?','tenant_id'=>999])
   ->assertOk()->assertJsonPath('reply.body','Winter Jacket is available. Price: 1500.00.');
  $this->withHeaders($h)->postJson($url,['visitor_token'=>$s['visitor_token'],
   'client_message_id'=>'m2','body'=>'Do you have a spaceship?'])
   ->assertOk()->assertJson(fn ($j)=>$j->where('reply.body',fn ($b)=>str_contains($b,"couldn't find"))->etc());
 }
 public function test_duplicate_message_no_duplicate_reply(): void {
  [, $w] = $this->shop(); $s = $this->start($w);
  $url = "/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages";
  $payload = ['visitor_token'=>$s['visitor_token'],'client_message_id'=>'dup1','body'=>'Winter Jacket?'];
  $this->withHeader('Origin','https://shop.example')->postJson($url,$payload)->assertOk();
  $this->withHeader('Origin','https://shop.example')->postJson($url,$payload)
   ->assertOk()->assertJsonPath('duplicate',true);
  $this->assertDatabaseCount('messages',2);
  $this->assertDatabaseHas('audit_logs',['event'=>'message.replied']);
 }
 public function test_widget_a_cannot_access_widget_b_conversation(): void {
  [, $a] = $this->shop(); [, $b] = $this->shop('Shoes','800.00');
  $s = $this->start($b);
  $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$a->public_id}/conversations/{$s['conversation_id']}/messages",
    ['visitor_token'=>$s['visitor_token'],'client_message_id'=>'x1','body'=>'Shoes?'])
   ->assertNotFound();
 }
 public function test_ai_failure_recovery_no_duplicate(): void {
  [, $w] = $this->shop(); $s = $this->start($w);
  $url = "/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages";
  $payload = ['visitor_token'=>$s['visitor_token'],'client_message_id'=>'f1','body'=>'Winter Jacket?'];
  $this->app->bind(AiProvider::class,fn () => new class implements AiProvider {
   public function reply(Merchant $m,string $msg,array $history = [], array $state = []): string { throw new RuntimeException('down'); }});
  $this->withHeader('Origin','https://shop.example')->postJson($url,$payload)
   ->assertStatus(202)->assertJsonPath('status','waiting_merchant');
  $this->assertDatabaseCount('messages',1);
  $this->app->bind(AiProvider::class,fn () => new \App\Ai\FakeProvider);
  $this->withHeader('Origin','https://shop.example')->postJson($url,$payload)
   ->assertOk()->assertJsonPath('reply.body','Winter Jacket is available. Price: 1500.00.');
  $this->assertDatabaseCount('messages',2);
 }
}
