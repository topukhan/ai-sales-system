<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Conversation extends Model {
 protected $guarded = [];
 // Never expose the visitor credential hash to the merchant inbox.
 protected $hidden = ['visitor_token_hash','channel_customer_id'];
 protected $casts = ['visitor_token_expires_at' => 'datetime','last_customer_message_at' => 'datetime',
  'context_slots' => 'array','pending_action' => 'array'];
 public const HANDLING_MODES = ['ai','human'];
 public function visitorTokenExpired(): bool {
  return !$this->visitor_token_hash || !$this->visitor_token_expires_at || $this->visitor_token_expires_at->isPast();
 }
 public const STATUSES = ['open','waiting_customer','waiting_merchant','closed'];
 public const TRANSITIONS = [
  'open' => ['waiting_customer','waiting_merchant','closed'],
  'waiting_customer' => ['open','waiting_merchant','closed'],
  'waiting_merchant' => ['open','waiting_customer','closed'],
  'closed' => ['open'],
 ];
 public function merchant() { return $this->belongsTo(Merchant::class,'tenant_id'); }
 public function messengerPage() { return $this->belongsTo(MessengerPage::class); }
 public function widget() { return $this->belongsTo(Widget::class); }
 public function assignee() { return $this->belongsTo(User::class,'assigned_user_id'); }
 public function orders() { return $this->hasMany(Order::class); }
 public function messages() { return $this->hasMany(Message::class)->orderBy('id'); }
 public function latestMessage() { return $this->hasOne(Message::class)->latestOfMany(); }
 public function unreadMessages() {
  return $this->hasMany(Message::class)->where('role','visitor')
   ->where('id','>', $this->last_read_message_id ?? 0);
 }
}
