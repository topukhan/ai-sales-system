<?php
namespace App\Messenger;
use App\Ai\AiProvider;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessengerPage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;
/**
 * Adapter only: translates verified Messenger events into the shared
 * Conversation/Message domain and sends the domain reply back. No sales,
 * pricing, or order rules live here; AI grounding is the widget's provider.
 */
class MessengerWebhookService {
 public function __construct(
  private AiProvider $ai,
  private MessengerClient $client,
 ) {}
 public function process(array $payload): void {
  if (($payload['object'] ?? null) !== 'page') return;
  foreach ((array) ($payload['entry'] ?? []) as $entry) {
   if (!is_array($entry)) continue;
   $pageId = isset($entry['id']) ? (string) $entry['id'] : '';
   foreach ((array) ($entry['messaging'] ?? []) as $event) {
    if (is_array($event)) $this->processEvent($pageId, $event);
   }
  }
 }
 private function processEvent(string $pageId, array $event): void {
  // Echoes/receipts are delivery state, never customer messages.
  if (isset($event['delivery']) || isset($event['read'])
   || !empty($event['message']['is_echo'])) return;
  $message = $event['message'] ?? null;
  if (!is_array($message)) return; // postbacks etc. not in v1
  $psid = isset($event['sender']['id']) ? (string) $event['sender']['id'] : '';
  $mid = isset($message['mid']) ? (string) $message['mid'] : '';
  $text = isset($message['text']) ? trim((string) $message['text']) : '';
  if ($pageId === '' || $psid === '' || $mid === '' || $text === ''
   || mb_strlen($text) > 4000 || mb_strlen($mid) > 191) return;
  // Tenant resolved ONLY from the stored page_id mapping. Any tenant_id in
  // the payload is ignored; unknown/inactive page is dropped.
  $page = MessengerPage::where('page_id', $pageId)->where('is_active', true)
   ->with('merchant')->first();
  if (!$page || !$page->merchant) {
   AuditLog::record(null, 'messenger.unknown_page', null, ['event' => 'message']);
   return;
  }
  $visitor = $this->persistInbound($page, $psid, $mid, $text);
  $conversation = $visitor->conversation;
  $reply = Message::where('conversation_id', $conversation->id)
   ->where('client_message_id', 'reply:'.$visitor->id)->first();
  if ($reply && $reply->delivery_status === 'sent') return; // duplicate delivery
  if (!$reply) {
   try {
    $replyText = $this->ai->reply($page->merchant, $visitor->body);
   } catch (Throwable $e) {
    $conversation->update(['status' => 'waiting_merchant']);
    AuditLog::record($page->tenant_id, 'ai.failed', $visitor,
     ['error_class' => get_class($e), 'channel' => 'messenger']);
    return; // persisted for inbox; duplicate delivery retries exactly once
   }
   $reply = DB::transaction(function () use ($page, $conversation, $visitor, $replyText) {
    $m = Message::firstOrCreate(
     ['conversation_id' => $conversation->id,
      'client_message_id' => 'reply:'.$visitor->id],
     ['tenant_id' => $page->tenant_id, 'role' => 'assistant',
      'body' => $replyText, 'channel' => 'messenger',
      'delivery_status' => 'pending']);
    if ($m->wasRecentlyCreated) {
     AuditLog::record($page->tenant_id, 'message.replied', $m,
      ['channel' => 'messenger']);
    }
    return $m;
   });
   if ($reply->delivery_status === 'sent') return;
  }
  $this->deliver($page, $conversation, $psid, $reply);
 }
 private function persistInbound(MessengerPage $page, string $psid, string $mid, string $text): Message {
  $existing = Message::where('tenant_id', $page->tenant_id)
   ->where('channel', 'messenger')->where('channel_message_id', $mid)
   ->with('conversation')->first();
  if ($existing) return $existing;
  try {
   return DB::transaction(function () use ($page, $psid, $mid, $text) {
    // Closed conversation is never reopened by the customer; a new inbound
    // message starts a fresh conversation (widget security rule).
    $conversation = Conversation::where('tenant_id', $page->tenant_id)
     ->where('channel', 'messenger')->where('messenger_page_id', $page->id)
     ->where('channel_customer_id', $psid)->where('status', '!=', 'closed')
     ->latest('id')->first();
    if (!$conversation) {
     $conversation = Conversation::create([
      'tenant_id' => $page->tenant_id, 'widget_id' => null,
      'visitor_token_hash' => null, 'visitor_token_expires_at' => null,
      'status' => 'open', 'channel' => 'messenger',
      'messenger_page_id' => $page->id, 'channel_customer_id' => $psid,
      'last_customer_message_at' => now()]);
     AuditLog::record($page->tenant_id, 'conversation.started', $conversation,
      ['channel' => 'messenger']);
    }
    $m = Message::firstOrCreate(
     ['tenant_id' => $page->tenant_id, 'channel' => 'messenger',
      'channel_message_id' => $mid],
     ['conversation_id' => $conversation->id, 'role' => 'visitor',
      'body' => $text, 'client_message_id' => 'messenger:'.$mid]);
    if ($m->wasRecentlyCreated) {
     $conversation->update(['last_customer_message_at' => now()]);
     AuditLog::record($page->tenant_id, 'message.received', $m,
      ['channel' => 'messenger']);
    }
    $m->setRelation('conversation', $conversation);
    return $m;
   });
  } catch (QueryException $e) {
   $existing = Message::where('tenant_id', $page->tenant_id)
    ->where('channel', 'messenger')->where('channel_message_id', $mid)
    ->with('conversation')->first();
   if ($existing) return $existing;
   throw $e;
  }
 }
 private function deliver(MessengerPage $page, Conversation $conversation, string $psid, Message $reply): void {
  try {
   $result = $this->client->sendText($page->page_id, $psid, $reply->body,
    $page->page_access_token);
  } catch (Throwable $e) {
   $reply->update(['delivery_status' => 'failed']);
   $conversation->update(['status' => 'waiting_merchant']);
   AuditLog::record($page->tenant_id, 'messenger.send_failed', $reply,
    ['error_class' => get_class($e)]);
   return; // no silent loss: inbox shows it, duplicate delivery retries send
  }
  $reply->update(['delivery_status' => 'sent',
   'channel_message_id' => $result['message_id'] ?? null]);
  $conversation->update(['status' => 'waiting_customer']);
  AuditLog::record($page->tenant_id, 'messenger.sent', $reply);
 }
}
