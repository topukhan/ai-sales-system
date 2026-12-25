<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
#[Fillable(['allowed_origins'])]
class Widget extends Model {
 protected function casts(): array { return ['allowed_origins'=>'array']; }
 protected static function booted(): void {
  static::creating(fn (Widget $w) => $w->public_id ??= 'wgt_'.Str::random(32));
 }
 public function merchant() { return $this->belongsTo(Merchant::class,'tenant_id'); }
 public function conversations() { return $this->hasMany(Conversation::class); }
 public function originAllowed(?string $origin): bool {
  if (!$origin) return false;
  $norm = fn ($o) => rtrim(strtolower(trim($o)),'/');
  return in_array($norm($origin), array_map($norm,$this->allowed_origins ?? []), true);
 }
}
