<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Conversation extends Model {
 protected $guarded = [];
 public function merchant() { return $this->belongsTo(Merchant::class,'tenant_id'); }
 public function widget() { return $this->belongsTo(Widget::class); }
 public function messages() { return $this->hasMany(Message::class)->orderBy('id'); }
}
