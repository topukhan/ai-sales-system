<?php
namespace App\Http\Controllers;
use App\Conversation\ConversationState;
use App\Models\AuditLog;
use App\Models\Order;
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
   'channel' => ['nullable', Rule::in(['messenger','website'])],
   'q' => 'nullable|string|max:100',
   'per_page' => 'nullable|integer|min:1|max:50',
  ]);
  $merchant = $r->user()->currentMerchant();
  $search = trim((string) ($data['q'] ?? ''));
  $conversations = Conversation::where('tenant_id',$merchant->id)
   ->when($data['status'] ?? null, fn ($q,$s) => $q->where('status',$s))
   ->when($data['channel'] ?? null, fn ($q,$s) => $q->where('channel',$s))
   ->when($search !== '', function ($q) use ($search, $merchant) {
    // Search message bodies + order customer fields, tenant-scoped,
    // LIKE wildcards escaped so %/_ in the query match literally.
    $like = '%'.addcslashes($search, '%_\\').'%';
    $q->where(function ($w) use ($like, $merchant) {
     $w->whereHas('messages', fn ($m) => $m->where('body','like',$like))
      ->orWhereIn('id', Order::where('tenant_id',$merchant->id)
       ->where(fn ($o) => $o->where('customer_name','like',$like)
        ->orWhere('customer_phone','like',$like)
        ->orWhere('delivery_address','like',$like))
       ->select('conversation_id'));
    });
   })
   ->with(['latestMessage','assignee:id,name'])
   ->withCount(['messages as unread_count' => fn ($q) => $q->where('role','visitor')
     ->whereRaw('messages.id > COALESCE(conversations.last_read_message_id, 0)')])
   ->orderByDesc('updated_at')->orderByDesc('id')
   ->paginate($data['per_page'] ?? 20);
  $active = Order::where('tenant_id',$merchant->id)
   ->whereIn('conversation_id',$conversations->pluck('id'))
   ->whereIn('status',['pending','confirmed'])->with('items')
   ->orderBy('id')->get()->keyBy('conversation_id');
  $conversations->each(fn ($c) => $c->active_order = $active[$c->id] ?? null);
  return ['conversations'=>$conversations,
   'members'=>$merchant->users()->select('users.id','users.name')->get()];
 }
 public function show(Request $r, int $conversation) {
  $c = $this->scoped($r,$conversation);
  $merchant = $r->user()->currentMerchant();
  $messages = $c->messages()->reorder('id','desc')->limit(200)->get()
   ->reverse()->values();
  $c->load('assignee:id,name');
  // All orders ever linked to this conversation, tenant-scoped, oldest
  // first, each with items + its system-event timeline. A message whose
  // order_id points at another tenant/conversation (corrupt/legacy)
  // resolves to order:null here, never to that order's data.
  $orders = Order::where('tenant_id',$merchant->id)
   ->where('conversation_id',$c->id)->with('items')->orderBy('id')->get();
  $timeline = Message::where('tenant_id',$merchant->id)
   ->where('conversation_id',$c->id)->where('role','system')
   ->whereIn('order_id',$orders->pluck('id'))->orderBy('id')->get()
   ->groupBy('order_id');
  $summary = fn (Order $o) => [
   'id'=>$o->id,'status'=>$o->status,
   'total'=>(string) $o->due_amount,'due_amount'=>(string) $o->due_amount,
   'grand_total'=>(string) $o->grand_total,'subtotal'=>(string) $o->subtotal,
   'discount'=>(string) $o->discount,
   'delivery_charge'=>(string) $o->delivery_charge,
   'cod_fee'=>(string) $o->cod_fee,'payment_method'=>$o->payment_method,
   'customer_name'=>$o->customer_name,'customer_phone'=>$o->customer_phone,
   'delivery_address'=>$o->delivery_address,
   'customer_confirmed_at'=>$o->customer_confirmed_at?->toIso8601String(),
   'created_at'=>$o->created_at?->toIso8601String(),
   'updated_at'=>$o->updated_at?->toIso8601String(),
   'items'=>$o->items->map(fn ($i) => ['id'=>$i->id,
     'product_id'=>$i->product_id,'name'=>$i->name,'quantity'=>$i->quantity,
     'unit_price'=>(string) $i->unit_price,
     'line_total'=>(string) $i->line_total])->values()->all()];
  $byId = $orders->keyBy('id');
  $data = $c->toArray();
  $data['messages'] = $messages->map(fn ($m) => array_merge($m->toArray(), [
   'metadata'=>$m->metadata,
   // Current order state, not the state when the event was recorded
   // (that snapshot is in metadata.status / metadata.total).
   'order'=>($m->order_id && isset($byId[$m->order_id]))
    ? $summary($byId[$m->order_id]) : null]))->values()->all();
  $data['linked_orders'] = $orders->map(fn (Order $o) => array_merge(
   $o->toArray(), ['timeline'=>($timeline[$o->id] ?? collect())
    ->map(fn ($m) => ['id'=>$m->id,'order_id'=>$m->order_id,
      'event'=>$m->metadata['event'] ?? null,'body'=>$m->body,
      'metadata'=>$m->metadata,
      'created_at'=>$m->created_at?->toIso8601String()])
    ->values()->all()]))->values()->all();
  $data['unread_count'] = $c->unreadMessages()->count();
  $data['active_order'] = ConversationState::activeOrder($merchant, $c);
  return $data;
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
 public function handling(Request $r, int $conversation) {
  $c = $this->scoped($r,$conversation);
  $this->authorize('update',$c);
  $data = $r->validate(['handling_mode'=>['required', Rule::in(Conversation::HANDLING_MODES)]]);
  DB::transaction(function () use ($r,$c,$data) {
   $slots = $c->context_slots ?? [];
   if ($data['handling_mode'] === 'ai') unset($slots['_human_ack_sent']);
   $c->update(['handling_mode'=>$data['handling_mode'],'context_slots'=>$slots,
    'status'=>$data['handling_mode'] === 'human' ? 'waiting_merchant'
     : ($c->status === 'waiting_merchant' ? 'open' : $c->status)]);
   AuditLog::record($c->tenant_id,'conversation.handling_changed',$c,
    ['user_id'=>$r->user()->id,'handling_mode'=>$data['handling_mode']]);
  });
  return ['id'=>$c->id,'handling_mode'=>$c->handling_mode,'status'=>$c->status];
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
