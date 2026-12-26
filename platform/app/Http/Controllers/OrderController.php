<?php
namespace App\Http\Controllers;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Orders\OrderEventRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class OrderController extends Controller {
 public function index(Request $r) {
  $this->authorize('viewAny',Order::class);
  $data = $r->validate(['status'=>['nullable',Rule::in(Order::STATUSES)],
   'per_page'=>'nullable|integer|min:1|max:50']);
  return Order::where('tenant_id',$r->user()->currentMerchant()->id)
   ->when($data['status'] ?? null, fn ($q,$s) => $q->where('status',$s))
   ->with('items')->orderByDesc('id')->paginate($data['per_page'] ?? 20);
 }
 public function status(Request $r, int $order) {
  $data = $r->validate(['status'=>['required',Rule::in(['confirmed','cancelled'])]]);
  $o = DB::transaction(function () use ($r,$order,$data) {
   $o = Order::where('tenant_id',$r->user()->currentMerchant()->id)
    ->lockForUpdate()->findOrFail($order);
   $this->authorize('update',$o);
   if (!in_array($data['status'], Order::TRANSITIONS[$o->status] ?? [], true)) {
    throw ValidationException::withMessages(['status'=>"Cannot move from {$o->status} to {$data['status']}."]);
   }
   if ($data['status'] === 'confirmed' && !$o->customer_confirmed_at) {
    throw ValidationException::withMessages(['status'=>'Customer has not confirmed this order yet.']);
   }
   $from = $o->status; $o->update(['status'=>$data['status']]);
   // Order-linked system event for the inbox timeline (merchant action
   // is named distinctly from customer confirm/cancel events).
   $event = $data['status'] === 'confirmed'
    ? 'order_merchant_confirmed' : 'order_merchant_cancelled';
   $conversation = $o->conversation_id ? Conversation::where(
    'tenant_id',$o->tenant_id)->find($o->conversation_id) : null;
   $eventMessage = $conversation ? OrderEventRecorder::record(
    $r->user()->currentMerchant(), $conversation, $o, $event,
    "Order #{$o->id} {$data['status']} by merchant. Total {$o->due_amount}.",
    "system:order:{$o->id}:{$event}",
    ['from_status'=>$from,'user_id'=>$r->user()->id]) : null;
   if ($data['status'] === 'cancelled' && $o->conversation_id) {
    // Clear remembered order slots so a later question/negotiation
    // cannot recreate the cancelled order from context.
    $c = Conversation::where('tenant_id',$o->tenant_id)
     ->lockForUpdate()->find($o->conversation_id);
    if ($c) {
     $slots = array_filter($c->context_slots ?? [],
      fn ($v,$k) => str_starts_with((string) $k,'_'), ARRAY_FILTER_USE_BOTH);
     $slots['_order_collecting'] = false;
     // Boundary = the cancellation event itself, so remembered slots
     // from before it can never resurrect this order.
     $slots['_slots_boundary_message_id'] = (int) ($eventMessage?->id
      ?? Message::where('conversation_id',$c->id)->max('id') ?? 0);
     $pending = ($c->pending_action['order_id'] ?? null) === $o->id
      ? null : $c->pending_action;
     $c->update(['context_slots'=>$slots,'pending_action'=>$pending]);
    }
   }
   AuditLog::record($o->tenant_id,'order.status_changed',$o,
    ['user_id'=>$r->user()->id,'from'=>$from,'to'=>$data['status']]);
   return $o;
  });
  return ['order'=>$o->load('items')];
 }
}
