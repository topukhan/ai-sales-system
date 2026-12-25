<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
// Merchant-defined delivery zone (name + charge), tenant-bound.
#[Fillable(['name','charge'])]
class DeliveryZone extends Model {
 protected function casts(): array { return ['charge'=>'decimal:2']; }
 public function merchant() { return $this->belongsTo(Merchant::class,'tenant_id'); }
 public function scopeForMerchant($q, Merchant $m) { return $q->where('tenant_id',$m->id); }
}
