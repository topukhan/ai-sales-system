<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class MessengerPage extends Model {
 protected $guarded = [];
 protected function casts(): array { return ['is_active' => 'boolean']; }
 public function merchant() { return $this->belongsTo(Merchant::class, 'tenant_id'); }
 public static function forMerchant(Merchant $m) {
  return static::where('tenant_id', $m->id);
 }
}
