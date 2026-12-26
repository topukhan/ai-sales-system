<?php
namespace App\Http\Controllers;
use App\Ai\AiProvider;
use App\Conversation\ConversationState;
use App\Conversation\SalesConversationService;
use App\Orders\DeterministicOrderExtractor;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Models\Widget;
use App\Orders\OrderEventRecorder;
use App\Orders\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
class PublicWidgetController extends Controller {
 private function widget(Request $r,string $publicId): Widget {
  $w = Widget::where('public_id',$publicId)->first();
  abort_if(!$w,404);
  abort_if($w->is_active === false,403,'Widget disabled');
  abort_if(!$w->originAllowed($r->header('Origin')),403,'Origin not allowed');
  return $w;
 }
 public function bootstrap(Request $r,string $publicId) {
  $w = $this->widget($r,$publicId);
  return ['widget'=>$w->public_id,'merchant'=>$w->merchant->name,'status'=>'open'];
 }
 public function start(Request $r,string $publicId) {
  $w = $this->widget($r,$publicId);
  $token = Str::random(48);
  $expires = now()->addDays(max(1,(int) config('security.visitor_token_ttl_days',30)));
  $c = Conversation::create(['tenant_id'=>$w->tenant_id,'widget_id'=>$w->id,
   'visitor_token_hash'=>hash('sha256',$token),'status'=>'open',
   'visitor_token_expires_at'=>$expires]);
  AuditLog::record($w->tenant_id,'conversation.started',$c);
  return response()->json(['conversation_id'=>$c->id,'visitor_token'=>$token,'status'=>$c->status,
   'visitor_token_expires_at'=>$expires->toIso8601String()],201);
 }
 private function ownedConversation(Widget $w,int $conversation,string $token): Conversation {
  $c = Conversation::where('id',$conversation)->where('widget_id',$w->id)->where('tenant_id',$w->tenant_id)->first();
  abort_if(!$c || !hash_equals($c->visitor_token_hash,hash('sha256',$token))
   || $c->visitorTokenExpired(),404);
  return $c;
 }
 public function fetch(Request $r,string $publicId,int $conversation) {
  $w = $this->widget($r,$publicId);
  $data = $r->validate(['after_id'=>'nullable|integer|min:0']);
  $c = $this->ownedConversation($w,$conversation,(string) $r->header('X-Visitor-Token',''));
  $messages = $c->messages()->where('id','>',$data['after_id'] ?? 0)
   ->whereIn('role',['visitor','assistant','merchant'])->limit(50)->get()
   ->map(fn ($m) => ['id'=>$m->id,'role'=>$m->role,'body'=>$m->body,
     'created_at'=>$m->created_at?->toIso8601String()]);
  return response()->json(['messages'=>$messages,'status'=>$c->status,
   'next_cursor'=>$messages->last()['id'] ?? ($data['after_id'] ?? 0)])
   ->header('Cache-Control','no-store, private');
 }
 public function message(Request $r,string $publicId,int $conversation) {
  $w = $this->widget($r,$publicId);
  $data = $r->validate(['visitor_token'=>'required|string','client_message_id'=>'required|string|max:128','body'=>'required|string|max:4000']);
  $c = $this->ownedConversation($w,$conversation,$data['visitor_token']);
  if ($c->status === 'closed') throw ValidationException::withMessages(
   ['body'=>'Conversation is closed.']);
  // Forged tenant_id in payload is ignored; tenant comes from widget mapping.
  $visitor = DB::transaction(function () use ($c,$w,$data) {
   $m = Message::firstOrCreate(
    ['conversation_id'=>$c->id,'client_message_id'=>$data['client_message_id']],
    ['tenant_id'=>$w->tenant_id,'role'=>'visitor','body'=>$data['body']]);
   if ($m->wasRecentlyCreated) AuditLog::record($w->tenant_id,'message.received',$m);
   return $m;
  });
  $reply = Message::where('conversation_id',$c->id)->where('client_message_id','reply:'.$visitor->id)->first();
  if ($reply && $reply->role === 'system') {
   return ['message'=>$visitor,'reply'=>null,'duplicate'=>true,'status'=>'waiting_merchant'];
  }
  if ($reply) return ['message'=>$visitor,'reply'=>$reply,'duplicate'=>true,'status'=>$c->status];
  try {
   $history = $c->messages()->where('role','!=','system')
    ->reorder('id','desc')->limit(20)->get()->reverse()
    ->map(fn ($m) => ['id'=>$m->id,'role'=>$m->role==='visitor'?'user':'model','body'=>$m->body])
    ->values()->all();
   $sales = app(SalesConversationService::class);
   $extraction = $sales->prepareExtraction($w->merchant, $c,
    (new DeterministicOrderExtractor)->extract($w->merchant, $history), $history);
   $handled = $sales->handle($w->merchant, $c, $visitor, $history, $extraction);
   if ($handled['handled'] && $handled['reply'] === null) {
    // Human handling: persisted for the merchant, AI paused.
    return ['message'=>$visitor,'reply'=>null,'duplicate'=>false,
     'status'=>'waiting_merchant'];
   }
   $text = $handled['handled'] ? $handled['reply']
    : app(AiProvider::class)->reply($w->merchant,$visitor->body,$history,
      ConversationState::build($w->merchant, $c->fresh()));
  } catch (Throwable $e) {
   $c->update(['status'=>'waiting_merchant']);
   AuditLog::record($w->tenant_id,'ai.failed',$visitor,['error_class'=>get_class($e)]);
   return response()->json(['message'=>$visitor,'reply'=>null,'duplicate'=>false,
    'status'=>$c->status,'error'=>'AI unavailable; message saved, retry with same client_message_id'],202);
  }
  $reply = DB::transaction(function () use ($c,$w,$visitor,$text) {
   $m = Message::firstOrCreate(
    ['conversation_id'=>$c->id,'client_message_id'=>'reply:'.$visitor->id],
    ['tenant_id'=>$w->tenant_id,'role'=>'assistant','body'=>$text]);
   if ($m->wasRecentlyCreated) AuditLog::record($w->tenant_id,'message.replied',$m);
   if (($c->fresh()->handling_mode ?? 'ai') !== 'human') {
    $c->update(['status'=>'waiting_customer']);
   }
   return $m;
  });
  return ['message'=>$visitor,'reply'=>$reply,'duplicate'=>false,
   'status'=>$c->fresh()->status];
 }
 public function proposeOrder(Request $r,string $publicId,int $conversation) {
  $w = $this->widget($r,$publicId);
  $data = $r->validate(['visitor_token'=>'required|string',
   'idempotency_key'=>'required|string|max:128',
   'delivery_zone_id'=>'nullable|integer',
   'payment_method'=>['nullable',Rule::in(Order::PAYMENT_METHODS)],
   'items'=>'required|array|min:1|max:20',
   'items.*.product_id'=>'required|integer',
   'items.*.quantity'=>'required|integer|min:1|max:100']);
  $c = $this->ownedConversation($w,$conversation,$data['visitor_token']);
  // Shared OrderService: server price authority, availability revalidation,
  // pricing snapshot, idempotency — same path as Messenger capture.
  [$order,$duplicate] = app(OrderService::class)->create($w->merchant,$c,
   $data['items'],$data['idempotency_key'],$data['delivery_zone_id'] ?? null,
   $data['payment_method'] ?? null);
  return $duplicate ? ['order'=>$order,'duplicate'=>true]
   : response()->json(['order'=>$order,'duplicate'=>false],201);
 }
 public function confirmOrder(Request $r,string $publicId,int $conversation,int $order) {
  $w = $this->widget($r,$publicId);
  $data = $r->validate(['visitor_token'=>'required|string']);
  $c = $this->ownedConversation($w,$conversation,$data['visitor_token']);
  $o = DB::transaction(function () use ($w,$c,$order) {
   $o = Order::where('tenant_id',$w->tenant_id)->where('conversation_id',$c->id)
    ->lockForUpdate()->find($order);
   abort_if(!$o,404);
   if ($o->status !== 'pending') throw ValidationException::withMessages(
    ['order'=>'Order is no longer pending.']);
   if (!$o->customer_confirmed_at) {
    $o->update(['customer_confirmed_at'=>now()]);
    OrderEventRecorder::record($w->merchant,$c,$o,'order_customer_confirmed',
     "Order #{$o->id} confirmed by customer. Total {$o->due_amount}.",
     "system:order:{$o->id}:order_customer_confirmed");
    AuditLog::record($w->tenant_id,'order.customer_confirmed',$o);
   }
   return $o;
  });
  return ['order'=>$o->load('items')];
 }
}
