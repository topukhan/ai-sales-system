<?php
namespace App\Http\Controllers;
use App\Ai\AiProvider;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Widget;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
class PublicWidgetController extends Controller {
 private function widget(Request $r,string $publicId): Widget {
  $w = Widget::where('public_id',$publicId)->first();
  abort_if(!$w,404);
  abort_if(!$w->originAllowed($r->header('Origin')),403,'Origin not allowed');
  return $w;
 }
 public function bootstrap(Request $r,string $publicId) {
  $w = $this->widget($r,$publicId);
  return ['widget'=>$w->public_id,'merchant'=>$w->merchant->name,'status'=>'open'];
 }
 public function start(Request $r,string $publicId) {
  $w = $this->widget($r,$publicId);
  $token = Str::random(48);
  $c = Conversation::create(['tenant_id'=>$w->tenant_id,'widget_id'=>$w->id,
   'visitor_token_hash'=>hash('sha256',$token),'status'=>'open']);
  AuditLog::record($w->tenant_id,'conversation.started',$c);
  return response()->json(['conversation_id'=>$c->id,'visitor_token'=>$token,'status'=>$c->status],201);
 }
 public function message(Request $r,string $publicId,int $conversation) {
  $w = $this->widget($r,$publicId);
  $data = $r->validate(['visitor_token'=>'required|string','client_message_id'=>'required|string|max:128','body'=>'required|string|max:4000']);
  $c = Conversation::where('id',$conversation)->where('widget_id',$w->id)->where('tenant_id',$w->tenant_id)->first();
  abort_if(!$c || !hash_equals($c->visitor_token_hash,hash('sha256',$data['visitor_token'])),404);
  // Forged tenant_id in payload is ignored; tenant comes from widget mapping.
  $visitor = DB::transaction(function () use ($c,$w,$data) {
   $m = Message::firstOrCreate(
    ['conversation_id'=>$c->id,'client_message_id'=>$data['client_message_id']],
    ['tenant_id'=>$w->tenant_id,'role'=>'visitor','body'=>$data['body']]);
   if ($m->wasRecentlyCreated) AuditLog::record($w->tenant_id,'message.received',$m);
   return $m;
  });
  $reply = Message::where('conversation_id',$c->id)->where('client_message_id','reply:'.$visitor->id)->first();
  if ($reply) return ['message'=>$visitor,'reply'=>$reply,'duplicate'=>true,'status'=>$c->status];
  try {
   $text = app(AiProvider::class)->reply($w->merchant,$visitor->body);
  } catch (Throwable $e) {
   $c->update(['status'=>'waiting_merchant']);
   AuditLog::record($w->tenant_id,'ai.failed',$visitor,['error'=>$e->getMessage()]);
   return response()->json(['message'=>$visitor,'reply'=>null,'duplicate'=>false,
    'status'=>$c->status,'error'=>'AI unavailable; message saved, retry with same client_message_id'],202);
  }
  $reply = DB::transaction(function () use ($c,$w,$visitor,$text) {
   $m = Message::firstOrCreate(
    ['conversation_id'=>$c->id,'client_message_id'=>'reply:'.$visitor->id],
    ['tenant_id'=>$w->tenant_id,'role'=>'assistant','body'=>$text]);
   if ($m->wasRecentlyCreated) AuditLog::record($w->tenant_id,'message.replied',$m);
   $c->update(['status'=>'waiting_customer']);
   return $m;
  });
  return ['message'=>$visitor,'reply'=>$reply,'duplicate'=>false,'status'=>'waiting_customer'];
 }
}
