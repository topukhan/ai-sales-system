<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Order extends Model {
 protected $guarded = [];
 protected function casts(): array {
  return ['total'=>'decimal:2','customer_confirmed_at'=>'datetime'];
 }
 public const STATUSES = ['pending','confirmed','cancelled'];
 public const TRANSITIONS = ['pending'=>['confirmed','cancelled'],'confirmed'=>[],'cancelled'=>[]];
 public function merchant() { return $this->belongsTo(Merchant::class,'tenant_id'); }
 public function conversation() { return $this->belongsTo(Conversation::class); }
 public function items() { return $this->hasMany(OrderItem::class); }
}
