<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
#[Fillable(['name','delivery_charge','free_delivery_threshold','cod_enabled','cod_fee'])]
class Merchant extends Model {
 use HasFactory;
 protected function casts(): array {
  return ['delivery_charge'=>'decimal:2','free_delivery_threshold'=>'decimal:2',
   'cod_enabled'=>'boolean','cod_fee'=>'decimal:2'];
 }
 public function users() { return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps(); }
 public function widgets() { return $this->hasMany(Widget::class,'tenant_id'); }
 public function conversations() { return $this->hasMany(Conversation::class,'tenant_id'); }
 public function products() { return $this->hasMany(Product::class,'tenant_id'); }
 public function messengerPages() { return $this->hasMany(MessengerPage::class,'tenant_id'); }
 public function deliveryZones() { return $this->hasMany(DeliveryZone::class,'tenant_id'); }
}
