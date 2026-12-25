<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class MessengerPage extends Model {
 protected $guarded = ['page_access_token', 'token_updated_at'];
 // Ciphertext at rest (APP_KEY); never serialized to dashboard/API/logs.
 protected $hidden = ['page_access_token'];
 protected function casts(): array {
  return ['is_active' => 'boolean', 'page_access_token' => 'encrypted',
   'token_updated_at' => 'datetime'];
 }
 // Raw ciphertext check: status must not decrypt (or fail on key issues).
 public function hasToken(): bool {
  return !empty($this->attributes['page_access_token'] ?? null);
 }
 public function merchant() { return $this->belongsTo(Merchant::class, 'tenant_id'); }
 public static function forMerchant(Merchant $m) {
  return static::where('tenant_id', $m->id);
 }
}
