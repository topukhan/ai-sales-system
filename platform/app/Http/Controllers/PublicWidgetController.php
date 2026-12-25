<?php
namespace App\Http\Controllers;
use App\Ai\AiProvider;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\DeliveryZone;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Models\Widget;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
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
  if ($reply) return ['message'=>$visitor,'reply'=>$reply,'duplicate'=>true,'status'=>$c->status];
  try {
   $text = app(AiProvider::class)->reply($w->merchant,$visitor->body);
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
   $c->update(['status'=>'waiting_customer']);
   return $m;
  });
  return ['message'=>$visitor,'reply'=>$reply,'duplicate'=>false,'status'=>'waiting_customer'];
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
  $existing = Order::where('tenant_id',$w->tenant_id)->where('conversation_id',$c->id)
   ->where('idempotency_key',$data['idempotency_key'])->with('items')->first();
  if ($existing) return ['order'=>$existing,'duplicate'=>true];
  // Server is price authority: client/AI-supplied prices and amounts
  // (total, delivery_charge, cod_fee, ...) are never read. Availability is
  // revalidated against current catalog state at order time, and every
  // amount component is computed from catalog + merchant pricing config
  // and snapshotted on the order (PRICING_AND_COD.md).
  try {
  $order = DB::transaction(function () use ($w,$c,$data) {
   $merchant = $w->merchant;
   $payment = $data['payment_method'] ?? null;
   if ($payment === 'cod' && !$merchant->cod_enabled) throw ValidationException::withMessages(
    ['payment_method'=>'Cash on delivery is not available from this merchant.']);
   $zone = null;
   if (!empty($data['delivery_zone_id'])) {
    $zone = DeliveryZone::where('tenant_id',$w->tenant_id)->find($data['delivery_zone_id']);
    if (!$zone) throw ValidationException::withMessages(
     ['delivery_zone_id'=>'Delivery zone not available from this merchant.']);
   }
   // Aggregate duplicate lines so count-based stock is checked on the
   // total requested quantity, not per line.
   $wanted = [];
   foreach ($data['items'] as $item) {
    $wanted[$item['product_id']] = ($wanted[$item['product_id']] ?? 0) + $item['quantity'];
   }
   $subtotal = '0.00'; $lines = [];
   foreach ($data['items'] as $item) {
    $product = Product::where('tenant_id',$w->tenant_id)->find($item['product_id']);
    if (!$product || !$product->is_active) throw ValidationException::withMessages(
     ['items'=>'Product not available from this merchant.']);
    if (!$product->isOrderable($wanted[$item['product_id']])) throw ValidationException::withMessages(
     ['items'=>"{$product->name} is out of stock."]);
    $line = bcmul((string) $product->price,(string) $item['quantity'],2);
    $subtotal = bcadd($subtotal,$line,2);
    $lines[] = ['tenant_id'=>$w->tenant_id,'product_id'=>$product->id,
     'name'=>$product->name,'unit_price'=>$product->price,
     'quantity'=>$item['quantity'],'line_total'=>$line];
   }
   $discount = '0.00';
   $delivery = $zone ? (string) $zone->charge : (string) $merchant->delivery_charge;
   if ($merchant->free_delivery_threshold !== null
    && bccomp($subtotal,(string) $merchant->free_delivery_threshold,2) >= 0) $delivery = '0.00';
   $codFee = $payment === 'cod' ? (string) $merchant->cod_fee : '0.00';
   $grand = bcadd(bcsub($subtotal,$discount,2),bcadd($delivery,$codFee,2),2);
   $advance = '0.00';
   $due = bcsub($grand,$advance,2);
   $o = Order::create(['tenant_id'=>$w->tenant_id,'conversation_id'=>$c->id,
    'status'=>'pending','idempotency_key'=>$data['idempotency_key'],
    'total'=>$grand,'subtotal'=>$subtotal,'discount'=>$discount,
    'delivery_charge'=>$delivery,'cod_fee'=>$codFee,'grand_total'=>$grand,
    'advance_paid'=>$advance,'due_amount'=>$due,
    'delivery_zone_name'=>$zone?->name,'payment_method'=>$payment]);
   $o->items()->createMany($lines);
   AuditLog::record($w->tenant_id,'order.proposed',$o,
    ['total'=>$grand,'subtotal'=>$subtotal,'delivery_charge'=>$delivery,
     'cod_fee'=>$codFee,'payment_method'=>$payment]);
   return $o->load('items');
  });
  return response()->json(['order'=>$order,'duplicate'=>false],201);
  } catch (QueryException $e) {
   $existing = Order::where('tenant_id',$w->tenant_id)->where('conversation_id',$c->id)
    ->where('idempotency_key',$data['idempotency_key'])->with('items')->first();
   if ($existing) return ['order'=>$existing,'duplicate'=>true];
   throw $e;
  }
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
    AuditLog::record($w->tenant_id,'order.customer_confirmed',$o);
   }
   return $o;
  });
  return ['order'=>$o->load('items')];
 }
}
