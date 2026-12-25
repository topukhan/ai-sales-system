<?php
namespace Tests\Feature;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class P2HardeningTest extends TestCase {
 use RefreshDatabase;
 private function shop(): Widget {
  $m = Merchant::factory()->create();
  $w = new Widget(['allowed_origins'=>['https://shop.example']]);
  $w->tenant_id = $m->id; $w->save();
  return $w;
 }
 private function start(Widget $w): array {
  return $this->withHeader('Origin','https://shop.example')
   ->postJson("/api/widget/{$w->public_id}/conversations")
   ->assertCreated()->assertJsonStructure(['visitor_token_expires_at'])->json();
 }
 public function test_expired_visitor_token_denied_like_wrong_token(): void {
  $w = $this->shop(); $s = $this->start($w);
  $url = "/api/widget/{$w->public_id}/conversations/{$s['conversation_id']}/messages";
  $h = ['Origin'=>'https://shop.example','X-Visitor-Token'=>$s['visitor_token']];
  $this->withHeaders($h)->getJson($url)->assertOk();
  Conversation::find($s['conversation_id'])
   ->update(['visitor_token_expires_at'=>now()->subMinute()]);
  $this->withHeaders($h)->getJson($url)->assertNotFound();
  $this->withHeader('Origin','https://shop.example')->postJson($url,
   ['visitor_token'=>$s['visitor_token'],'client_message_id'=>'x1','body'=>'hi'])
   ->assertNotFound();
  $this->assertDatabaseCount('messages',0);
 }
 public function test_per_widget_global_cap_bounds_distributed_ips(): void {
  config(['rate_limits.widget_bootstrap'=>100,'rate_limits.widget_bootstrap_global'=>2]);
  $w = $this->shop(); $other = $this->shop();
  foreach (['203.0.113.1','203.0.113.2'] as $ip) {
   $this->call('GET',"/api/widget/{$w->public_id}/bootstrap",[],[],[],
    ['HTTP_ORIGIN'=>'https://shop.example','REMOTE_ADDR'=>$ip,
     'HTTP_ACCEPT'=>'application/json'])->assertOk();
  }
  // Third distinct IP: per-IP cap untouched, global cap blocks.
  $this->call('GET',"/api/widget/{$w->public_id}/bootstrap",[],[],[],
   ['HTTP_ORIGIN'=>'https://shop.example','REMOTE_ADDR'=>'203.0.113.3',
    'HTTP_ACCEPT'=>'application/json'])->assertTooManyRequests();
  // Another merchant's widget is unaffected.
  $this->call('GET',"/api/widget/{$other->public_id}/bootstrap",[],[],[],
   ['HTTP_ORIGIN'=>'https://shop.example','REMOTE_ADDR'=>'203.0.113.3',
    'HTTP_ACCEPT'=>'application/json'])->assertOk();
 }
 public function test_register_existing_email_gets_generic_response(): void {
  $existing = User::factory()->create(['email'=>'taken@example.com']);
  $payload = ['name'=>'New','email'=>'Taken@Example.com','password'=>'password123',
   'password_confirmation'=>'password123','merchant_name'=>'New Shop'];
  $this->postJson('/register',$payload)->assertOk()
   ->assertJsonPath('redirect','/login')
   ->assertJsonMissing(['errors'])
   ->assertDontSee('taken',false);
  $this->assertGuest();
  $this->assertDatabaseCount('users',1);
  $this->assertDatabaseCount('merchants',0);
  // Non-JSON path: redirect to login with generic status, no errors.
  $this->post('/register',$payload)->assertRedirect('/login')
   ->assertSessionHas('status')->assertSessionHasNoErrors();
  $this->assertGuest();
  $this->assertSame($existing->id,User::first()->id);
 }
}
