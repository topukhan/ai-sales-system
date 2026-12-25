<?php
namespace App\Http\Controllers;
use App\Models\AuditLog;
use App\Models\Order;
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
   AuditLog::record($o->tenant_id,'order.status_changed',$o,
    ['user_id'=>$r->user()->id,'from'=>$from,'to'=>$data['status']]);
   return $o;
  });
  return ['order'=>$o->load('items')];
 }
}
