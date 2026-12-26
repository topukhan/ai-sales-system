<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Message extends Model {
 protected $guarded = [];
 protected $hidden = ['channel_message_id'];
 protected function casts(): array { return ['metadata' => 'array']; }
 public function conversation() { return $this->belongsTo(Conversation::class); }
 // Order this system event describes (null for ordinary messages).
 // Callers exposing it must tenant-scope: see InboxController::show.
 public function order() { return $this->belongsTo(Order::class); }
}
