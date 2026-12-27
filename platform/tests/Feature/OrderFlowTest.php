<?php
namespace Tests\Feature;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class OrderFlowTest extends TestCase {
 use RefreshDatabase;
 private function shop(string $price='1500.00'): array {
  $m = Merchant::factory()->create();
  $p = new Product(['name'=>'Winter Jacket','price'=>$price]); $p->tenant_id=$m->id; $p->save();
  $w = new Widget(['allowed_origins'=>['https://shop.example']]); $w->tenant_id=$m->id; $w->save();
  $u = User::factory()->create(); $m->users()->attach($u->id,['role'=>'owner']);
  $s = $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations")->assertCreated()->json();
  return [$m,$w,$u,$p,$s];
 }
 private function propose(Widget $w,array $s,array $payload) {
  return $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/orders",$payload);
 }
 public function test_forged_price_ignored_catalog_price_used_and_duplicate_idempotent(): void {
  [, $w, , $p, $s] = $this->shop();
  $payload = ['visitor_token'=>$s['visitor_token'],'idempotency_key'=>'ord-1',
   'items'=>[['product_id'=>$p->id,'quantity'=>2,'price'=>'1.00','unit_price'=>'1.00']],'total'=>'2.00'];
  $r = $this->propose($w,$s,$payload)->assertCreated()
   ->assertJsonPath('order.total','3000.00')
   ->assertJsonPath('order.items.0.unit_price','1500.00')
   ->assertJsonPath('order.status','pending');
  $this->propose($w,$s,$payload)->assertOk()->assertJsonPath('duplicate',true)
   ->assertJsonPath('order.id',$r->json('order.id'));
  $this->assertDatabaseCount('orders',1);
 }
 public function test_other_merchant_product_rejected(): void {
  [, $w, , , $s] = $this->shop();
  [, , , $other] = $this->shop('800.00');
  $this->propose($w,$s,['visitor_token'=>$s['visitor_token'],'idempotency_key'=>'x',
   'items'=>[['product_id'=>$other->id,'quantity'=>1]]])->assertUnprocessable();
  $this->assertDatabaseCount('orders',0);
 }
 public function test_customer_confirmation_then_merchant_confirm_and_transitions(): void {
  [, $w, $u, $p, $s] = $this->shop();
  $id = $this->propose($w,$s,['visitor_token'=>$s['visitor_token'],'idempotency_key'=>'o1',
   'items'=>[['product_id'=>$p->id,'quantity'=>1]]])->assertCreated()->json('order.id');
  // Merchant cannot confirm before customer confirmation.
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/inbox/orders/{$id}/status",['status'=>'confirmed'])
   ->assertUnprocessable();
  $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/orders/{$id}/confirm",
    ['visitor_token'=>$s['visitor_token']])->assertOk()
   ->assertJson(fn ($j)=>$j->where('order.customer_confirmed_at',fn ($v)=>$v!==null)->etc());
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->getJson('/inbox/orders')->assertOk()
   ->assertJsonPath('data.0.id',$id);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/inbox/orders/{$id}/status",['status'=>'confirmed'])
   ->assertOk()->assertJsonPath('order.status','confirmed');
  // Terminal state cannot move again.
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/inbox/orders/{$id}/status",['status'=>'cancelled'])
   ->assertUnprocessable();
  $this->assertDatabaseHas('audit_logs',['event'=>'order.customer_confirmed']);
  $this->assertDatabaseHas('audit_logs',['event'=>'order.status_changed']);
 }
 public function test_cross_tenant_order_invisible_and_unchangeable(): void {
  [, $w, , $p, $s] = $this->shop();
  [, , $otherUser] = $this->shop();
  $id = $this->propose($w,$s,['visitor_token'=>$s['visitor_token'],'idempotency_key'=>'o2',
   'items'=>[['product_id'=>$p->id,'quantity'=>1]]])->assertCreated()->json('order.id');
  $this->actingAsMerchant($otherUser, $otherUser->merchants()->firstOrFail())->getJson('/inbox/orders')->assertOk()
   ->assertJsonPath('data',[]);
  $this->actingAsMerchant($otherUser, $otherUser->merchants()->firstOrFail())->patchJson("/inbox/orders/{$id}/status",['status'=>'cancelled'])
   ->assertNotFound();
  $this->assertSame('pending',Order::find($id)->status);
 }
 public function test_merchant_cancel_pending(): void {
  [, $w, $u, $p, $s] = $this->shop();
  $id = $this->propose($w,$s,['visitor_token'=>$s['visitor_token'],'idempotency_key'=>'o3',
   'items'=>[['product_id'=>$p->id,'quantity'=>1]]])->assertCreated()->json('order.id');
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->patchJson("/inbox/orders/{$id}/status",['status'=>'cancelled'])
   ->assertOk()->assertJsonPath('order.status','cancelled');
 }
}
