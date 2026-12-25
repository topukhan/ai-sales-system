<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Message extends Model {
 protected $guarded = [];
 protected $hidden = ['channel_message_id'];
 public function conversation() { return $this->belongsTo(Conversation::class); }
}
