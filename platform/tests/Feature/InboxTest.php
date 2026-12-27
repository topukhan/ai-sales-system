<?php
namespace Tests\Feature;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\User;
use App\Models\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class InboxTest extends TestCase {
 use RefreshDatabase;
 private function shop(string $status='waiting_merchant'): array {
  $user = User::factory()->create();
  $merchant = Merchant::factory()->create();
  $merchant->users()->attach($user->id,['role'=>'owner']);
  $widget = new Widget(['allowed_origins'=>['https://shop.example']]);
  $widget->tenant_id = $merchant->id; $widget->save();
  $conversation = Conversation::create(['tenant_id'=>$merchant->id,'widget_id'=>$widget->id,
   'visitor_token_hash'=>hash('sha256','secret-token'),'status'=>$status]);
  Message::create(['tenant_id'=>$merchant->id,'conversation_id'=>$conversation->id,
   'role'=>'visitor','body'=>'Jacket price?']);
  return [$user,$merchant,$conversation];
 }
 public function test_list_is_tenant_scoped_with_unread_filter_and_pagination(): void {
  $this->getJson('/inbox/conversations')->assertUnauthorized();
  [$user,,$mine] = $this->shop();
  $this->shop('open');
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson('/inbox/conversations')
   ->assertOk()->assertJsonCount(1,'conversations.data')
   ->assertJsonPath('conversations.data.0.id',$mine->id)
   ->assertJsonPath('conversations.data.0.unread_count',1)
   ->assertJsonPath('conversations.data.0.latest_message.body','Jacket price?')
   ->assertJsonMissingPath('conversations.data.0.visitor_token_hash');
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson('/inbox/conversations?status=open')
   ->assertOk()->assertJsonCount(0,'conversations.data');
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson('/inbox/conversations?status=bogus')->assertUnprocessable();
 }
 public function test_search_and_channel_filter_are_tenant_scoped(): void {
  [$user,$merchant,$mine] = $this->shop();
  $msg = Conversation::create(['tenant_id'=>$merchant->id,'widget_id'=>null,
   'status'=>'open','channel'=>'messenger']);
  Message::create(['tenant_id'=>$merchant->id,'conversation_id'=>$msg->id,
   'role'=>'visitor','body'=>'Tallow ache?','channel'=>'messenger']);
  $this->shop(); // other tenant, same "Jacket price?" body
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson('/inbox/conversations?q=Jacket')
   ->assertOk()->assertJsonCount(1,'conversations.data')
   ->assertJsonPath('conversations.data.0.id',$mine->id);
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson('/inbox/conversations?channel=messenger')
   ->assertOk()->assertJsonCount(1,'conversations.data')
   ->assertJsonPath('conversations.data.0.id',$msg->id);
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson('/inbox/conversations?q=%25')
   ->assertOk()->assertJsonCount(0,'conversations.data');
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson('/inbox/conversations?channel=bogus')
   ->assertUnprocessable();
 }
 public function test_cross_tenant_detail_and_actions_are_404_without_leak(): void {
  [$user] = $this->shop();
  [,$otherMerchant,$other] = $this->shop();
  $member = User::factory()->create();
  $otherMerchant->users()->attach($member->id,['role'=>'member']);
  $base = "/inbox/conversations/{$other->id}";
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson($base)->assertNotFound();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->postJson("$base/read")->assertNotFound();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->postJson("$base/reply",['body'=>'hi'])->assertNotFound();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->patchJson("$base/status",['status'=>'closed'])->assertNotFound();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->patchJson("$base/assign",['assigned_user_id'=>$member->id])->assertNotFound();
  $this->assertSame('waiting_merchant',$other->fresh()->status);
  $this->assertDatabaseCount('messages',2);
 }
 public function test_manual_reply_persisted_audited_and_marks_read(): void {
  [$user,,$c] = $this->shop();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->postJson("/inbox/conversations/{$c->id}/reply",['body'=>'Price 1500, order korben?'])
   ->assertCreated()->assertJsonPath('message.role','merchant')
   ->assertJsonPath('status','waiting_customer');
  $this->assertDatabaseHas('messages',['conversation_id'=>$c->id,'role'=>'merchant','body'=>'Price 1500, order korben?']);
  $this->assertDatabaseHas('audit_logs',['event'=>'conversation.manual_reply','tenant_id'=>$c->tenant_id]);
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson('/inbox/conversations')
   ->assertJsonPath('conversations.data.0.unread_count',0);
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->postJson("/inbox/conversations/{$c->id}/reply",['body'=>''])
   ->assertUnprocessable();
 }
 public function test_mark_read_then_new_visitor_message_is_unread_again(): void {
  [$user,$merchant,$c] = $this->shop();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->postJson("/inbox/conversations/{$c->id}/read")
   ->assertOk()->assertJsonPath('unread_count',0);
  Message::create(['tenant_id'=>$merchant->id,'conversation_id'=>$c->id,
   'role'=>'visitor','body'=>'Delivery charge?']);
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->getJson("/inbox/conversations/{$c->id}")
   ->assertOk()->assertJsonPath('unread_count',1)
   ->assertJsonCount(2,'messages');
 }
 public function test_status_transitions_valid_invalid_and_audited(): void {
  [$user,,$c] = $this->shop('closed');
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->patchJson("/inbox/conversations/{$c->id}/status",['status'=>'waiting_merchant'])
   ->assertUnprocessable();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->postJson("/inbox/conversations/{$c->id}/reply",['body'=>'hi'])
   ->assertUnprocessable();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->patchJson("/inbox/conversations/{$c->id}/status",['status'=>'open'])
   ->assertOk()->assertJsonPath('status','open');
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->patchJson("/inbox/conversations/{$c->id}/status",['status'=>'bogus'])
   ->assertUnprocessable();
  $this->assertDatabaseHas('audit_logs',['event'=>'conversation.status_changed']);
 }
 public function test_assignment_only_to_own_merchant_members(): void {
  [$user,$merchant,$c] = $this->shop();
  $teammate = User::factory()->create();
  $merchant->users()->attach($teammate->id,['role'=>'member']);
  $outsider = User::factory()->create();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->patchJson("/inbox/conversations/{$c->id}/assign",
   ['assigned_user_id'=>$outsider->id])->assertUnprocessable();
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->patchJson("/inbox/conversations/{$c->id}/assign",
   ['assigned_user_id'=>$teammate->id])->assertOk()
   ->assertJsonPath('assignee.name',$teammate->name);
  $this->assertDatabaseHas('audit_logs',['event'=>'conversation.assigned']);
  $this->actingAsMerchant($user, $user->merchants()->firstOrFail())->patchJson("/inbox/conversations/{$c->id}/assign",
   ['assigned_user_id'=>null])->assertOk()->assertJsonPath('assigned_user_id',null);
 }
}
