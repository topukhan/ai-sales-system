<?php
namespace Tests\Feature;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
// Load/abuse sanity (RC gate): duplicate bursts collapse to one record via
// unique constraints, rate limits trip under burst and isolate per widget,
// polling stays correct under volume. Sequential race simulation: true
// parallelism needs MySQL + processes; unique indexes are the real guard.
class LoadAbuseTest extends TestCase {
 use RefreshDatabase;
 private function shop(): array {
  $u = User::factory()->create(); $m = Merchant::factory()->create();
  $m->users()->attach($u->id,['role'=>'owner']);
  $p = new Product(['name'=>'Jacket','price'=>'100.00']); $p->tenant_id=$m->id; $p->save();
  $w = new Widget(['allowed_origins'=>['https://shop.example']]); $w->tenant_id=$m->id; $w->save();
  $s = $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations")->assertCreated()->json();
  return [$u,$m,$p,$w,$s];
 }
 private function msg(Widget $w,array $s,string $id,string $body='hi') {
  return $this->withHeaders(['Origin'=>'https://shop.example',
    'X-Visitor-Token'=>$s['visitor_token']])
   ->postJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages",
    ['visitor_token'=>$s['visitor_token'],'client_message_id'=>$id,'body'=>$body]);
 }
 public function test_duplicate_message_burst_collapses_to_one(): void {
  [,,,$w,$s] = $this->shop();
  for ($i=0;$i<10;$i++) $this->msg($w,$s,'dup-1')->assertSuccessful();
  $this->assertSame(1,Message::where('role','visitor')->count());
  $this->assertSame(1,Message::where('role','assistant')->count());
 }
 public function test_duplicate_order_burst_collapses_to_one(): void {
  [,, $p,$w,$s] = $this->shop();
  $payload = ['visitor_token'=>$s['visitor_token'],'idempotency_key'=>'burst-1',
   'items'=>[['product_id'=>$p->id,'quantity'=>1]]];
  $ids = [];
  for ($i=0;$i<10;$i++) {
   $r = $this->withHeader('Origin','https://shop.example')
    ->postJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/orders",$payload);
   $r->assertSuccessful(); $ids[] = $r->json('order.id');
  }
  $this->assertSame(1,count(array_unique($ids)));
  $this->assertSame(1,Order::count());
 }
 public function test_message_rate_limit_trips_under_burst(): void {
  config(['rate_limits.widget_messages'=>3]);
  [,,,$w,$s] = $this->shop();
  for ($i=1;$i<=3;$i++) $this->msg($w,$s,"m$i")->assertSuccessful();
  $this->msg($w,$s,'m4')->assertStatus(429);
  // Rejected burst writes nothing.
  $this->assertSame(3,Message::where('role','visitor')->count());
 }
 public function test_polling_volume_cursor_no_duplicates_or_skips(): void {
  [,,,$w,$s] = $this->shop();
  for ($i=1;$i<=25;$i++) $this->msg($w,$s,"p$i","msg $i")->assertSuccessful();
  $seen = []; $after = 0;
  for ($page=0;$page<10;$page++) {
   $res = $this->withHeaders(['Origin'=>'https://shop.example',
     'X-Visitor-Token'=>$s['visitor_token']])
    ->getJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages?after_id=$after")
    ->assertOk()->json();
   $batch = $res['messages'] ?? $res;
   if (!$batch) break;
   foreach ($batch as $m) { $seen[] = $m['id']; $after = max($after,$m['id']); }
  }
  $this->assertSame($seen,array_values(array_unique($seen)));
  $this->assertSame(Message::count(),count($seen));
  $sorted = $seen; sort($sorted); $this->assertSame($sorted,$seen);
 }
 public function test_security_headers_on_dashboard_and_widget_api(): void {
  [,,,$w,$s] = $this->shop();
  $this->get('/login')->assertOk()
   ->assertHeader('X-Content-Type-Options','nosniff')
   ->assertHeader('X-Frame-Options','DENY')
   ->assertHeader('Referrer-Policy','same-origin');
  $this->withHeaders(['Origin'=>'https://shop.example',
    'X-Visitor-Token'=>$s['visitor_token']])
   ->getJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages")
   ->assertOk()->assertHeader('X-Content-Type-Options','nosniff')
   ->assertHeader('Cache-Control','no-store, private');
 }
}
