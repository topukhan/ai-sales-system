<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
#[Fillable(['name','price','description','availability_status','availability_source','stock_count','is_active','availability_updated_at'])]
class Product extends Model {
 use HasFactory;
 public const AVAILABILITY_STATUSES = ['in_stock','low_stock','out_of_stock'];
 public const AVAILABILITY_SOURCES = ['status','count'];
 public const LOW_STOCK_THRESHOLD = 5;
 protected function casts(): array {
  return ['price'=>'decimal:2','stock_count'=>'integer','is_active'=>'boolean',
   'availability_updated_at'=>'datetime'];
 }
 // Count-based availability derives status; status-based never has a count.
 public static function deriveStatus(?int $count): string {
  if ($count === null || $count <= 0) return 'out_of_stock';
  return $count <= self::LOW_STOCK_THRESHOLD ? 'low_stock' : 'in_stock';
 }
 public function isOrderable(int $quantity = 1): bool {
  if (!$this->is_active || $this->availability_status === 'out_of_stock') return false;
  if ($this->availability_source === 'count'
   && ($this->stock_count === null || $this->stock_count < $quantity)) return false;
  return true;
 }
 public function orderItems() { return $this->hasMany(OrderItem::class); }
 public function merchant() { return $this->belongsTo(Merchant::class,'tenant_id'); }
 public function scopeForMerchant($q, Merchant $m) { return $q->where('tenant_id',$m->id); }
}
