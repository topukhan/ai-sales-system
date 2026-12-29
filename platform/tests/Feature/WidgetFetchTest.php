<?php
namespace Tests\Feature;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Product;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class WidgetFetchTest extends TestCase {
 use RefreshDatabase;
 private function shop(): array {
  $m = Merchant::factory()->create();
  $p = new Product(['name'=>'Winter Jacket','price'=>'1500.00']); $p->tenant_id=$m->id; $p->save();
  $w = new Widget(['allowed_origins'=>['https://shop.example']]); $w->tenant_id=$m->id; $w->save();
  $u = User::factory()->create(); $m->users()->attach($u->id,['role'=>'owner']);
  return [$m,$w,$u];
 }
 private function start(Widget $w): array {
  return $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations")->assertCreated()->json();
 }
 private function fetch(Widget $w,array $s,string $token,int $after=0) {
  return $this->withHeaders(['Origin'=>'https://shop.example','X-Visitor-Token'=>$token])
   ->getJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages?after_id={$after}");
 }
 public function test_visitor_sees_merchant_reply_with_cursor_no_duplicates(): void {
  [, $w, $u] = $this->shop(); $s = $this->start($w);
  $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages",
    ['visitor_token'=>$s['visitor_token'],'client_message_id'=>'m1','body'=>'Winter Jacket?'])->assertOk();
  $this->actingAsMerchant($u, $u->merchants()->firstOrFail())->postJson("/inbox/conversations/{$s['conversation_id']}/reply",
   ['body'=>'Yes, in stock.'])->assertCreated();
  $r = $this->fetch($w,$s,$s['visitor_token'])->assertOk()
   ->assertHeader('Cache-Control','no-store, private');
  $msgs = $r->json('messages');
  $this->assertSame(['visitor','assistant','merchant'], array_column($msgs,'role'));
  $this->assertSame('Yes, in stock.', $msgs[2]['body']);
  $this->assertSame(['id','role','body','created_at'], array_keys($msgs[2]));
  // Polling again from cursor returns nothing new (no duplicates).
  $this->fetch($w,$s,$s['visitor_token'],$r->json('next_cursor'))
   ->assertOk()->assertJsonPath('messages',[]);
 }
 public function test_cross_widget_and_wrong_token_denied(): void {
  [, $a] = $this->shop(); [, $b] = $this->shop();
  $s = $this->start($b);
  $this->fetch($a,$s,$s['visitor_token'])->assertNotFound();
  $this->fetch($b,$s,'wrong-token')->assertNotFound();
  $this->withHeader('Origin','https://shop.example')
   ->getJson("/api/widget/{$b->public_id}/conversations/{$s['conversation_id']}/messages")
   ->assertNotFound();
 }
 public function test_fetch_rate_limited(): void {
  config(['rate_limits.widget_fetch'=>2]);
  [, $w] = $this->shop(); $s = $this->start($w);
  $this->fetch($w,$s,$s['visitor_token'])->assertOk();
  $this->fetch($w,$s,$s['visitor_token'])->assertOk();
  $this->fetch($w,$s,$s['visitor_token'])->assertStatus(429);
 }
}
