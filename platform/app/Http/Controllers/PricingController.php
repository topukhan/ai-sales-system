<?php
namespace App\Http\Controllers;
use App\Models\AuditLog;
use App\Models\DeliveryZone;
use App\Models\Merchant;
use Illuminate\Http\Request;
// Merchant pricing config (PRICING_AND_COD.md): delivery charge, free
// threshold, COD on/off + fee, and merchant-defined delivery zones.
// Everything is resolved from the signed-in user's current merchant;
// client-sent tenant_id is never read, cross-tenant zones are 404.
class PricingController extends Controller {
 private function merchant(Request $r): Merchant {
  $m = $r->user()->currentMerchant();
  abort_if(!$m,403);
  return $m;
 }
 private function payload(Merchant $m): array {
  return [
   'delivery_charge'=>$m->delivery_charge,
   'free_delivery_threshold'=>$m->free_delivery_threshold,
   'cod_enabled'=>(bool) $m->cod_enabled,
   'cod_fee'=>$m->cod_fee,
   'ai_waive_limit'=>$m->ai_waive_limit ?? '0.00',
   'zones'=>DeliveryZone::forMerchant($m)->orderBy('name')->get(),
  ];
 }
 public function show(Request $r) { return $this->payload($this->merchant($r)); }
 public function update(Request $r) {
  $m = $this->merchant($r);
  $data = $r->validate([
   'delivery_charge'=>'required|numeric|min:0|max:100000000',
   'free_delivery_threshold'=>'nullable|numeric|min:0|max:100000000',
   'cod_enabled'=>'required|boolean',
   'cod_fee'=>'required|numeric|min:0|max:100000000',
   // Optional for older clients; absent = keep current limit.
   'ai_waive_limit'=>'sometimes|numeric|min:0|max:100000000',
  ]);
  $m->update($data);
  AuditLog::record($m->id,'pricing.updated',null,['user_id'=>$r->user()->id]);
  return $this->payload($m->fresh());
 }
 public function zones(Request $r) {
  return DeliveryZone::forMerchant($this->merchant($r))->orderBy('name')->get();
 }
 public function storeZone(Request $r) {
  $m = $this->merchant($r);
  $data = $r->validate(['name'=>'required|string|max:100',
   'charge'=>'required|numeric|min:0|max:100000000']);
  $z = new DeliveryZone($data); $z->tenant_id = $m->id; $z->save();
  AuditLog::record($m->id,'pricing.zone_created',$z,['user_id'=>$r->user()->id]);
  return response()->json($z,201);
 }
 public function updateZone(Request $r, int $zone) {
  $m = $this->merchant($r);
  $z = DeliveryZone::forMerchant($m)->findOrFail($zone);
  $z->update($r->validate(['name'=>'required|string|max:100',
   'charge'=>'required|numeric|min:0|max:100000000']));
  AuditLog::record($m->id,'pricing.zone_updated',$z,['user_id'=>$r->user()->id]);
  return $z;
 }
 public function destroyZone(Request $r, int $zone) {
  $m = $this->merchant($r);
  $z = DeliveryZone::forMerchant($m)->findOrFail($zone);
  $z->delete();
  AuditLog::record($m->id,'pricing.zone_deleted',null,
   ['user_id'=>$r->user()->id,'zone_id'=>$zone]);
  return response()->noContent();
 }
}
