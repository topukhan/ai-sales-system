<?php
namespace Tests\Feature;
use App\Ai\FakeProvider;
use App\Models\DeliveryZone;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class AvailabilityPricingTest extends TestCase {
 use RefreshDatabase;
 private function shop(array $productAttrs = [], array $merchantAttrs = []): array {
  $m = Merchant::factory()->create($merchantAttrs);
  $p = new Product(array_merge(['name'=>'Winter Jacket','price'=>'1000.00'],$productAttrs));
  $p->tenant_id = $m->id; $p->save();
  $w = new Widget(['allowed_origins'=>['https://shop.example']]);
  $w->tenant_id = $m->id; $w->save();
  $u = User::factory()->create(); $m->users()->attach($u->id,['role'=>'owner']);
  $s = $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations")->assertCreated()->json();
  return [$m,$w,$u,$p,$s];
 }
 private function propose(Widget $w,array $s,array $payload) {
  return $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/orders",
    array_merge(['visitor_token'=>$s['visitor_token'],'idempotency_key'=>'k-'.uniqid()],$payload));
 }
 private function zone(Merchant $m,string $name='Inside Dhaka',string $charge='80.00'): DeliveryZone {
  $z = new DeliveryZone(['name'=>$name,'charge'=>$charge]); $z->tenant_id = $m->id; $z->save();
  return $z;
 }

 public function test_out_of_stock_and_inactive_products_rejected_at_order_time(): void {
  [, $w, , $p, $s] = $this->shop(['availability_status'=>'out_of_stock']);
  $this->propose($w,$s,['items'=>[['product_id'=>$p->id,'quantity'=>1]]])
   ->assertUnprocessable();
  [, $w2, , $p2, $s2] = $this->shop(['is_active'=>false]);
  $this->propose($w2,$s2,['items'=>[['product_id'=>$p2->id,'quantity'=>1]]])
   ->assertUnprocessable();
  $this->assertDatabaseCount('orders',0);
 }

 public function test_count_source_derives_status_and_enforces_quantity(): void {
  [, , $u] = $this->shop();
  foreach ([[0,'out_of_stock'],[3,'low_stock'],[5,'low_stock'],[6,'in_stock']] as [$count,$status]) {
   $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/products',['name'=>"Item {$count}",'price'=>100,
     'availability_source'=>'count','stock_count'=>$count,
     'availability_status'=>'in_stock']) // sent status ignored for count source
    ->assertCreated()->assertJsonPath('availability_status',$status)
    ->assertJsonPath('stock_count',$count);
  }
  // Count source without a count is rejected, never guessed.
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/products',['name'=>'No Count','price'=>100,
    'availability_source'=>'count'])->assertUnprocessable();
  // Status source clears any count.
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/products',['name'=>'Status Only','price'=>100,
     'availability_source'=>'status','availability_status'=>'low_stock','stock_count'=>9])
   ->assertCreated()->assertJsonPath('availability_status','low_stock')
   ->assertJsonPath('stock_count',null);
  // Quantity above synced count rejected (incl. duplicate lines summed);
  // quantity within count allowed even when low_stock.
  [, $w, , $p, $s] = $this->shop(['availability_source'=>'count','stock_count'=>3,
   'availability_status'=>'low_stock']);
  $this->propose($w,$s,['items'=>[['product_id'=>$p->id,'quantity'=>4]]])
   ->assertUnprocessable();
  $this->propose($w,$s,['items'=>[['product_id'=>$p->id,'quantity'=>2],
    ['product_id'=>$p->id,'quantity'=>2]]])->assertUnprocessable();
  $this->propose($w,$s,['items'=>[['product_id'=>$p->id,'quantity'=>3]]])
   ->assertCreated()->assertJsonPath('order.subtotal','3000.00');
 }

 public function test_pricing_zone_cod_snapshot_and_forged_amounts_ignored(): void {
  [$m,$w,$u,$p,$s] = $this->shop([],['delivery_charge'=>'60.00',
   'free_delivery_threshold'=>'5000.00','cod_enabled'=>true,'cod_fee'=>'20.00']);
  $zone = $this->zone($m);
  $r = $this->propose($w,$s,['delivery_zone_id'=>$zone->id,'payment_method'=>'cod',
    'items'=>[['product_id'=>$p->id,'quantity'=>2]],
    // Forged amounts: none of these may be read.
    'subtotal'=>'1.00','delivery_charge'=>'0.00','cod_fee'=>'0.00',
    'grand_total'=>'1.00','total'=>'1.00','due_amount'=>'0.00','discount'=>'999.00'])
   ->assertCreated()
   ->assertJsonPath('order.subtotal','2000.00')
   ->assertJsonPath('order.discount','0.00')
   ->assertJsonPath('order.delivery_charge','80.00')
   ->assertJsonPath('order.delivery_zone_name','Inside Dhaka')
   ->assertJsonPath('order.cod_fee','20.00')
   ->assertJsonPath('order.grand_total','2100.00')
   ->assertJsonPath('order.total','2100.00')
   ->assertJsonPath('order.advance_paid','0.00')
   ->assertJsonPath('order.due_amount','2100.00')
   ->assertJsonPath('order.payment_method','cod');
  // Snapshot: later catalog/config edits never recalculate the order.
  $p->update(['price'=>'5.00']);
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->putJson('/pricing',['delivery_charge'=>1,
    'free_delivery_threshold'=>null,'cod_enabled'=>true,'cod_fee'=>1])->assertOk();
  $order = Order::find($r->json('order.id'));
  $this->assertSame('2100.00',$order->grand_total);
  $this->assertSame('80.00',$order->delivery_charge);
 }

 public function test_free_delivery_threshold_boundary_and_default_charge(): void {
  [$m,$w,,$p,$s] = $this->shop([],['delivery_charge'=>'60.00',
   'free_delivery_threshold'=>'2000.00','cod_enabled'=>true,'cod_fee'=>'20.00']);
  $zone = $this->zone($m);
  // Below threshold: zone charge applies.
  $this->propose($w,$s,['delivery_zone_id'=>$zone->id,'payment_method'=>'prepaid',
    'items'=>[['product_id'=>$p->id,'quantity'=>1]]])->assertCreated()
   ->assertJsonPath('order.delivery_charge','80.00')
   ->assertJsonPath('order.cod_fee','0.00')
   ->assertJsonPath('order.grand_total','1080.00');
  // Exactly at threshold: delivery free, COD fee still applies.
  $this->propose($w,$s,['delivery_zone_id'=>$zone->id,'payment_method'=>'cod',
    'items'=>[['product_id'=>$p->id,'quantity'=>2]]])->assertCreated()
   ->assertJsonPath('order.delivery_charge','0.00')
   ->assertJsonPath('order.grand_total','2020.00');
  // No zone: merchant default charge.
  [, $w2, , $p2, $s2] = $this->shop([],['delivery_charge'=>'60.00']);
  $this->propose($w2,$s2,['items'=>[['product_id'=>$p2->id,'quantity'=>1]]])
   ->assertCreated()->assertJsonPath('order.delivery_charge','60.00')
   ->assertJsonPath('order.delivery_zone_name',null)
   ->assertJsonPath('order.grand_total','1060.00');
 }

 public function test_cod_disabled_rejects_cod_but_allows_prepaid(): void {
  [, $w, , $p, $s] = $this->shop([],['cod_enabled'=>false,'cod_fee'=>'20.00']);
  $this->propose($w,$s,['payment_method'=>'cod',
    'items'=>[['product_id'=>$p->id,'quantity'=>1]]])->assertUnprocessable();
  $this->propose($w,$s,['payment_method'=>'prepaid',
    'items'=>[['product_id'=>$p->id,'quantity'=>1]]])->assertCreated()
   ->assertJsonPath('order.cod_fee','0.00');
  $this->assertDatabaseCount('orders',1);
 }

 public function test_pricing_config_and_zones_are_tenant_isolated(): void {
  [$ma,$wa,$ua,$pa,$sa] = $this->shop([],['delivery_charge'=>'60.00']);
  [$mb,,$ub] = $this->shop([],['delivery_charge'=>'10.00']);
  $zoneB = $this->zone($mb,'Other Zone','999.00');
  // Config read/update touches only the caller's merchant.
  $this->actingAsMerchant($ua, $ua->merchants()->firstOrFail())->getJson('/pricing')->assertOk()
   ->assertJsonPath('delivery_charge','60.00')->assertJsonPath('zones',[]);
  $this->actingAsMerchant($ua, $ua->merchants()->firstOrFail())->putJson('/pricing',['delivery_charge'=>70,
    'free_delivery_threshold'=>null,'cod_enabled'=>false,'cod_fee'=>0])->assertOk()
   ->assertJsonPath('delivery_charge','70.00')->assertJsonPath('cod_enabled',false);
  $this->assertSame('10.00',$mb->fresh()->delivery_charge);
  // Cross-tenant zone update/delete are 404; zone stays intact.
  $this->actingAsMerchant($ua, $ua->merchants()->firstOrFail())->putJson("/pricing/zones/{$zoneB->id}",
    ['name'=>'Hacked','charge'=>1])->assertNotFound();
  $this->actingAsMerchant($ua, $ua->merchants()->firstOrFail())->deleteJson("/pricing/zones/{$zoneB->id}")->assertNotFound();
  $this->assertDatabaseHas('delivery_zones',['id'=>$zoneB->id,'name'=>'Other Zone']);
  // Own zone CRUD works.
  $zoneA = $this->actingAsMerchant($ua, $ua->merchants()->firstOrFail())->postJson('/pricing/zones',
    ['name'=>'Inside','charge'=>50])->assertCreated()->json();
  $this->actingAsMerchant($ua, $ua->merchants()->firstOrFail())->putJson("/pricing/zones/{$zoneA['id']}",
    ['name'=>'Inside Dhaka','charge'=>55])->assertOk()
   ->assertJsonPath('charge','55.00');
  $this->actingAsMerchant($ub, $ub->merchants()->firstOrFail())->getJson('/pricing')->assertOk()
   ->assertJsonCount(1,'zones')->assertJsonPath('zones.0.name','Other Zone');
  $this->actingAsMerchant($ua, $ua->merchants()->firstOrFail())->deleteJson("/pricing/zones/{$zoneA['id']}")->assertNoContent();
  // Another merchant's zone in an order is rejected, not priced.
  $this->propose($wa,$sa,['delivery_zone_id'=>$zoneB->id,
    'items'=>[['product_id'=>$pa->id,'quantity'=>1]]])->assertUnprocessable();
  $this->assertDatabaseCount('orders',0);
 }

 public function test_availability_and_pricing_validation(): void {
  [, $w, $u, $p, $s] = $this->shop();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/products',['name'=>'X','price'=>1,
    'availability_status'=>'plenty'])->assertUnprocessable();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/products',['name'=>'X','price'=>1,
    'availability_source'=>'warehouse'])->assertUnprocessable();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/products',['name'=>'X','price'=>1,
    'availability_source'=>'count','stock_count'=>-1])->assertUnprocessable();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->putJson('/pricing',['delivery_charge'=>-5,
    'free_delivery_threshold'=>null,'cod_enabled'=>true,'cod_fee'=>0])
   ->assertUnprocessable();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/pricing/zones',['name'=>'','charge'=>10])
   ->assertUnprocessable();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson('/pricing/zones',['name'=>'Z','charge'=>-1])
   ->assertUnprocessable();
  $this->propose($w,$s,['payment_method'=>'card',
    'items'=>[['product_id'=>$p->id,'quantity'=>1]]])->assertUnprocessable();
  $this->assertDatabaseCount('orders',0);
 }

 public function test_fake_provider_states_availability_without_count(): void {
  [$m] = $this->shop(['availability_status'=>'out_of_stock','price'=>'1500.00']);
  $fake = new FakeProvider();
  $this->assertSame('Winter Jacket is out of stock. Price: 1500.00.',
   $fake->reply($m,'Winter Jacket ache?'));
  $p2 = new Product(['name'=>'Summer Shirt','price'=>'700.00',
   'availability_source'=>'count','stock_count'=>3,'availability_status'=>'low_stock']);
  $p2->tenant_id = $m->id; $p2->save();
  $reply = $fake->reply($m,'Summer Shirt?');
  $this->assertSame('Summer Shirt is low stock. Price: 700.00.',$reply);
  $this->assertStringNotContainsString('3',$reply);
  // Inactive products are not offered at all.
  $p2->update(['is_active'=>false]);
  $this->assertStringNotContainsString('Summer Shirt',$fake->reply($m,'list products'));
 }
}
