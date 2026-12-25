<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
#[Fillable(['name','price'])]
class Product extends Model {
 use HasFactory;
 protected function casts(): array { return ['price'=>'decimal:2']; }
 public function merchant() { return $this->belongsTo(Merchant::class,'tenant_id'); }
 public function scopeForMerchant($q, Merchant $m) { return $q->where('tenant_id',$m->id); }
}
