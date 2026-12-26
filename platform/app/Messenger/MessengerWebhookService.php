<?php
namespace App\Messenger;
use App\Ai\AiProvider;
use App\Ai\OrderExtractor;
use App\Conversation\ConversationState;
use App\Conversation\SalesConversationService;
use App\Orders\DeterministicOrderExtractor;
use App\Orders\OrderCaptureService;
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
  private ?OrderCaptureService $capture = null,
  private ?DeterministicOrderExtractor $deterministic = null,
  private ?SalesConversationService $sales = null,
 ) {
  $this->capture ??= app(OrderCaptureService::class);
  $this->deterministic ??= new DeterministicOrderExtractor;
  $this->sales ??= app(SalesConversationService::class);
 }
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
  $uiPayload = null;
  if (!is_array($message) && is_array($event['postback'] ?? null)) {
   // Postback button: payload is authoritative, title is display text.
   $uiPayload = (string) ($event['postback']['payload'] ?? '');
   $message = ['mid' => 'postback:'.($event['timestamp'] ?? '')
     .':'.($event['sender']['id'] ?? ''),
    'text' => (string) ($event['postback']['title'] ?? $uiPayload)];
  }
  if (!is_array($message)) return;
  if (is_array($message['quick_reply'] ?? null)) {
   $uiPayload = (string) ($message['quick_reply']['payload'] ?? '');
  }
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
  // 'skipped' = AI paused for human handling: persist-only, already acked.
  if ($reply && in_array($reply->delivery_status, ['sent', 'skipped'], true)) return;
  if (!$reply) {
   try {
    $replyText = $this->replyText($page, $conversation, $visitor, $uiPayload);
    if ($replyText === null) return; // human handling: saved for merchant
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
      'metadata' => $this->replyOptions
       ? ['quick_replies' => $this->replyOptions] : null,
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

 /** Recent turns oldest-first, current customer message last. */
 private function history(Conversation $conversation): array {
  return $conversation->messages()->where('role', '!=', 'system')
   ->reorder('id', 'desc')->limit(20)->get()
   ->reverse()->map(fn ($m) => [
    'id' => $m->id,
    'role' => $m->role === 'visitor' ? 'user' : 'model',
    'body' => $m->body])->values()->all();
 }
 /**
  * Order capture first: extraction proposes, backend validates and
  * authorizes. Deterministic extraction always runs; the AI extractor
  * only fills gaps when order intent/partial fields are present (cost).
  * No order intent -> history-aware AI reply.
  */
 private array $replyOptions = [];
 private function replyText(MessengerPage $page, Conversation $conversation,
  Message $visitor, ?string $uiPayload = null): ?string {
  $history = $this->history($conversation);
  if (($conversation->handling_mode ?? 'ai') === 'human') {
   // Human takeover: no extraction, no AI call, no send. Persist only.
   $handled = $this->sales->handle($page->merchant, $conversation,
    $visitor, $history, ['intent_type' => 'question']);
   return $handled['reply'];
  }
  $extraction = $this->deterministic->extract($page->merchant, $history);
  if ($uiPayload) $extraction['ui_payload'] = $uiPayload; // UI wins
  $partial = $extraction['intent'] || $extraction['product_id']
   || $extraction['phone'] || $extraction['customer_name']
   || $extraction['address']
   || ($extraction['intent_type'] ?? 'question') !== 'question'
   || $conversation->pending_action
   || ConversationState::activeOrder($page->merchant, $conversation);
  if ($partial && !$uiPayload && $this->ai instanceof OrderExtractor) {
   try {
    $ai = $this->ai->extractOrder($page->merchant, $history);
   } catch (Throwable) {
    $ai = null; // deterministic extraction still stands
   }
   if ($ai) {
    foreach (['product_id','customer_name','phone','address','negotiate_kind',
     'requested_discount','modify_address','modify_phone','modify_quantity',
     'response'] as $f) {
     if (empty($extraction[$f]) && !empty($ai[$f])) $extraction[$f] = $ai[$f];
    }
    $extraction['intent'] = $extraction['intent'] || !empty($ai['intent']);
    $extraction['conditional_cancel'] = !empty($extraction['conditional_cancel'])
     || !empty($ai['conditional_cancel']);
    if (($extraction['intent_type'] ?? 'question') === 'question'
     && ($ai['intent_type'] ?? 'question') !== 'question') {
     $extraction['intent_type'] = $ai['intent_type'];
    }
    if (($ai['quantity'] ?? 1) > 1) $extraction['quantity'] = $ai['quantity'];
   }
  }
  // Known slots merged in (never re-asked); post-order handling
  // (negotiate/cancel/modify/handoff/human pause) before any AI reply.
  $extraction = $this->sales->prepareExtraction($page->merchant, $conversation, $extraction, $history);
  $handled = $this->sales->handle($page->merchant, $conversation, $visitor, $history, $extraction);
  if ($handled['handled']) {
   $this->replyOptions = $handled['options'] ?? [];
   return $handled['reply'];
  }
  $captured = $this->capture->handle($page->merchant, $conversation,
   $history, $extraction);
  if ($captured !== null) return $captured;
  $state = ConversationState::build($page->merchant, $conversation->fresh());
  return $this->ai->reply($page->merchant, $visitor->body, $history, $state);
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
    $page->page_access_token,
    $reply->metadata['quick_replies'] ?? []);
  } catch (Throwable $e) {
   $reply->update(['delivery_status' => 'failed']);
   $conversation->update(['status' => 'waiting_merchant']);
   AuditLog::record($page->tenant_id, 'messenger.send_failed', $reply,
    ['error_class' => get_class($e)]);
   return; // no silent loss: inbox shows it, duplicate delivery retries send
  }
  $reply->update(['delivery_status' => 'sent',
   'channel_message_id' => $result['message_id'] ?? null]);
  // Handoff ack delivered: still waiting on the merchant, not customer.
  if (($conversation->fresh()->handling_mode ?? 'ai') !== 'human') {
   $conversation->update(['status' => 'waiting_customer']);
  }
  AuditLog::record($page->tenant_id, 'messenger.sent', $reply);
 }
}
