<?php
namespace App\Http\Controllers;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Messenger\MessengerClient;
use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class InboxController extends Controller {
 private function scoped(Request $r, int $id): Conversation {
  // Query is tenant-scoped first: another merchant's conversation is a 404,
  // leaking neither existence nor data. Policy is defense-in-depth.
  $c = Conversation::where('tenant_id',$r->user()->currentMerchant()->id)->findOrFail($id);
  $this->authorize('view',$c);
  return $c;
 }
 public function index(Request $r) {
  $this->authorize('viewAny',Conversation::class);
  $data = $r->validate([
   'status' => ['nullable', Rule::in(Conversation::STATUSES)],
   'per_page' => 'nullable|integer|min:1|max:50',
  ]);
  $merchant = $r->user()->currentMerchant();
  $conversations = Conversation::where('tenant_id',$merchant->id)
   ->when($data['status'] ?? null, fn ($q,$s) => $q->where('status',$s))
   ->with(['latestMessage','assignee:id,name'])
   ->withCount(['messages as unread_count' => fn ($q) => $q->where('role','visitor')
     ->whereRaw('messages.id > COALESCE(conversations.last_read_message_id, 0)')])
   ->orderByDesc('updated_at')->orderByDesc('id')
   ->paginate($data['per_page'] ?? 20);
  return ['conversations'=>$conversations,
   'members'=>$merchant->users()->select('users.id','users.name')->get()];
 }
 public function show(Request $r, int $conversation) {
  $c = $this->scoped($r,$conversation);
  $c->setRelation('messages',$c->messages()->reorder('id','desc')->limit(200)->get()->reverse()->values());
  $c->load('assignee:id,name');
  $c->unread_count = $c->unreadMessages()->count();
  return $c;
 }
 public function read(Request $r, int $conversation) {
  $c = $this->scoped($r,$conversation);
  $this->authorize('update',$c);
  $c->update(['last_read_message_id'=>$c->messages()->max('id')]);
  return ['id'=>$c->id,'unread_count'=>0];
 }
 public function reply(Request $r, int $conversation) {
  $c = $this->scoped($r,$conversation);
  $this->authorize('update',$c);
  $data = $r->validate(['body'=>'required|string|max:4000']);
  if ($c->status === 'closed') {
   throw ValidationException::withMessages(['body'=>'Conversation is closed; reopen it before replying.']);
  }
  $isMessenger = $c->channel === 'messenger';
  if ($isMessenger && (!$c->last_customer_message_at
   || $c->last_customer_message_at->lt(now()->subHours(24)))) {
   // Outside Meta's 24h window: queue for merchant, send nothing.
   throw ValidationException::withMessages(
    ['body'=>'Outside the 24-hour Messenger window; reply not sent.']);
  }
  $message = DB::transaction(function () use ($r,$c,$data,$isMessenger) {
   $m = Message::create(['tenant_id'=>$c->tenant_id,'conversation_id'=>$c->id,
    'role'=>'merchant','body'=>$data['body'],
    'channel'=>$isMessenger ? 'messenger' : 'website',
    'delivery_status'=>$isMessenger ? 'pending' : null]);
   $c->update(['status'=>'waiting_customer','last_read_message_id'=>$m->id]);
   AuditLog::record($c->tenant_id,'conversation.manual_reply',$m,['user_id'=>$r->user()->id]);
   return $m;
  });
  if ($isMessenger) {
   try {
    $page = $c->messengerPage;
    if (!$page || !$page->is_active) throw new \RuntimeException('Page disconnected.');
    $result = app(MessengerClient::class)
     ->sendText($page->page_id, (string) $c->channel_customer_id, $message->body,
      $page->page_access_token);
    $message->update(['delivery_status'=>'sent',
     'channel_message_id'=>$result['message_id'] ?? null]);
    AuditLog::record($c->tenant_id,'messenger.sent',$message);
   } catch (\Throwable $e) {
    $message->update(['delivery_status'=>'failed']);
    $c->update(['status'=>'waiting_merchant']);
    AuditLog::record($c->tenant_id,'messenger.send_failed',$message,
     ['error_class'=>get_class($e)]);
    return response()->json(['message'=>$message,'status'=>$c->status,
     'error'=>'Messenger send failed; message saved in inbox.'],502);
   }
  }
  return response()->json(['message'=>$message,'status'=>$c->status],201);
 }
 public function status(Request $r, int $conversation) {
  $c = $this->scoped($r,$conversation);
  $this->authorize('update',$c);
  $data = $r->validate(['status'=>['required', Rule::in(Conversation::STATUSES)]]);
  $from = $c->status;
  if (!in_array($data['status'], Conversation::TRANSITIONS[$from] ?? [], true)) {
   throw ValidationException::withMessages(['status'=>"Cannot move from {$from} to {$data['status']}."]);
  }
  DB::transaction(function () use ($r,$c,$from,$data) {
   $c->update(['status'=>$data['status']]);
   AuditLog::record($c->tenant_id,'conversation.status_changed',$c,
    ['user_id'=>$r->user()->id,'from'=>$from,'to'=>$data['status']]);
  });
  return ['id'=>$c->id,'status'=>$c->status];
 }
 public function assign(Request $r, int $conversation) {
  $c = $this->scoped($r,$conversation);
  $this->authorize('update',$c);
  $data = $r->validate(['assigned_user_id'=>'nullable|integer']);
  $assigneeId = $data['assigned_user_id'] ?? null;
  if ($assigneeId !== null && !$r->user()->currentMerchant()->users()->whereKey($assigneeId)->exists()) {
   throw ValidationException::withMessages(['assigned_user_id'=>'Assignee must be a member of this merchant.']);
  }
  DB::transaction(function () use ($r,$c,$assigneeId) {
   $c->update(['assigned_user_id'=>$assigneeId]);
   AuditLog::record($c->tenant_id,'conversation.assigned',$c,
    ['user_id'=>$r->user()->id,'assigned_user_id'=>$assigneeId]);
  });
  $c->load('assignee:id,name');
  return ['id'=>$c->id,'assigned_user_id'=>$c->assigned_user_id,'assignee'=>$c->assignee];
 }
}
