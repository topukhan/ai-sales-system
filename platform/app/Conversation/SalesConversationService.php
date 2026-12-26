<?php
namespace App\Conversation;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use App\Orders\DeterministicOrderExtractor;
use App\Orders\OrderEventRecorder;
use Illuminate\Support\Facades\DB;
/**
 * Post-order conversation handling, before any AI reply, shared by
 * Messenger and the widget. Extraction only proposes intent; this
 * service authorizes against DB state (active order + merchant pricing
 * policy) and applies changes server-side with audit + system event.
 * Returns ['handled'=>bool,'reply'=>?string]; handled with reply null
 * means persist-only (AI paused for human handling, ack already sent).
 * Not handled = caller falls through to order capture / AI reply.
 */
class SalesConversationService {
 /** Merge known slots into extraction (never re-ask) and persist new. */
 public function prepareExtraction(Merchant $merchant,
  Conversation $conversation, array $extraction, array $history = []): array {
  $slots = $conversation->context_slots ?? [];
  $order = ConversationState::activeOrder($merchant, $conversation);
  $type = $extraction['intent_type'] ?? 'question';
  $currentExplicit = !empty($extraction['current_order_intent'])
   || $type === 'confirm'
   || (($extraction['response'] ?? null) === 'yes'
    && in_array($type, ['order', 'confirm'], true));
  // A cancelled latest order is a hard boundary: remembered slots from
  // before it must not resurrect it. This also repairs conversations
  // cancelled before slot-clearing existed.
  $latestOrder = $order ?: Order::where('tenant_id', $merchant->id)
   ->where('conversation_id', $conversation->id)->latest('id')->first();
  $boundary = $slots['_slots_boundary_message_id'] ?? null;
  if (!$order && $latestOrder?->status === 'cancelled' && $boundary === null) {
   $boundary = $this->cancelBoundary($conversation, $latestOrder);
   $slots = $this->clearedSlots($slots, $boundary);
  }
  // Stale ORDERING expires after 30 min without a turn: this message
  // starts in BROWSING, known slots are kept for an explicit resume,
  // and a bare slot answer no longer captures or slot-prompts.
  $prevMode = ConversationState::mode($conversation);
  $orderingExpired = $prevMode === 'ORDERING'
   && $this->orderingStale($conversation, $slots, $history);
  if ($orderingExpired) {
   $prevMode = 'BROWSING';
   $slots['_mode'] = 'BROWSING';
   $slots['_order_collecting'] = false;
   $slots['_catalog_active'] = false;
  }
  $extraction['ordering_expired'] = $orderingExpired;
  $hasOrderSlots = (bool) array_intersect_key($slots, array_flip(
   ['product_id', 'quantity', 'customer_name', 'phone', 'address']));
  // Legacy conversations mid-collection have slots but no flag yet.
  // An explicit false flag means paused (browsing/greeting/expiry):
  // kept slots alone must not restart collection.
  $collecting = !$orderingExpired && (!empty($slots['_order_collecting'])
   || (!array_key_exists('_order_collecting', $slots)
    && !$order && $boundary === null && $hasOrderSlots));
  if ($currentExplicit && in_array($type, ['order', 'confirm'], true)) {
   $collecting = true;
  }
  $captureAllowed = in_array($type, ['order', 'confirm'], true)
   && ($currentExplicit || $collecting);
  // --- Mode state machine: BROWSING|ORDERING|CONFIRMING|HANDOFF ---
  // UI payload (quick-reply/postback) outranks free-text extraction.
  $uiPayload = $extraction['ui_payload'] ?? null;
  if (is_string($uiPayload) && str_starts_with($uiPayload, 'catalog:')) {
   $type = 'catalog'; $extraction['intent_type'] = 'catalog';
   $extraction['catalog_action'] = substr($uiPayload, 8);
   $currentExplicit = false; $captureAllowed = false;
  }
  // Ordinal references resolve ONLY against the last shown list
  // snapshot, bounds-checked. Out of bounds / unavailable / no
  // snapshot: browsing clarification, never a slot prompt, never a
  // catalog search, never a guessed product from history.
  $ordinalProductId = null;
  $ordinal = $extraction['ordinal_position'] ?? null;
  $bareOrdinal = $extraction['bare_ordinal'] ?? null;
  $human = ($conversation->handling_mode ?? 'ai') === 'human';
  $cancelPending = ($conversation->pending_action['type'] ?? null)
   === 'cancel_confirmation';
  $quantityPending = ($slots['_pending_question'] ?? null) === 'quantity';
  $selectedId = $slots['_selected_product_id'] ?? $slots['product_id'] ?? null;
  $latestUserText = trim((string) (collect($history)->where('role', 'user')
   ->last()['body'] ?? ''));
  // Quantity answer guard: we just asked "koyta lagbe?" (or are
  // mid-ORDERING with a product known) — a bare number is the
  // quantity, never a new list selection. "2 ta" counts too, as does
  // giving name/phone/address instead (proceeds with quantity 1).
  $qtyAnswer = null;
  if ($quantityPending && $selectedId && !$human && !$cancelPending) {
   if ($bareOrdinal !== null) {
    $qtyAnswer = $bareOrdinal;
   } elseif (preg_match('/^(\d{1,3})\s*(?:ta|টি|টা|pcs?|pieces?)\b/iu',
     DeterministicOrderExtractor::banglaDigits($latestUserText), $qm)) {
    $qtyAnswer = (int) $qm[1];
   } elseif (!empty($extraction['customer_name'])
     || !empty($extraction['phone']) || !empty($extraction['address'])) {
    $qtyAnswer = max(1, (int) ($extraction['quantity'] ?? 1));
   }
  } elseif ($bareOrdinal !== null && $prevMode === 'ORDERING'
    && $selectedId && !$human && !$cancelPending) {
   $qtyAnswer = $bareOrdinal; // slot answer while collecting
  }
  if ($qtyAnswer !== null) {
   if ($qtyAnswer < 1 || $qtyAnswer > 100) {
    $type = 'catalog'; $extraction['intent_type'] = 'catalog';
    $extraction['catalog_action'] = 'quantity_invalid';
    $currentExplicit = false; $captureAllowed = false;
   } else {
    unset($slots['_pending_question']);
    $slots['quantity'] = $qtyAnswer;
    $extraction['quantity'] = $qtyAnswer;
    $extraction['quantity_answered'] = true;
    $extraction['product_id'] = (int) $selectedId;
    $ordinalProductId = (int) $selectedId;
    $extraction['intent'] = true;
    $type = 'order'; $extraction['intent_type'] = 'order';
    $currentExplicit = true; $collecting = true; $captureAllowed = true;
   }
  } elseif ($bareOrdinal !== null && !$human && !$cancelPending
    && !$uiPayload) {
   if (!empty($slots['_catalog_awaiting'])) {
    // 31+ narrowing menu: 1/2/3 are menu choices, not products.
    $type = 'catalog'; $extraction['intent_type'] = 'catalog';
    $extraction['catalog_action'] = match ($bareOrdinal) {
     1 => 'bestseller', 2 => 'budget_ask', 3 => 'search_ask',
     default => 'ordinal_invalid'};
    $extraction['ordinal_snapshot_count'] = 3;
    $currentExplicit = false; $captureAllowed = false;
   } elseif ($prevMode === 'BROWSING'
     || ($prevMode === 'ORDERING' && !$selectedId)) {
    // Bare selection ("4th" / "4" / "the 4th" after a list): show
    // that product's details and ask order/quantity. No order yet,
    // no slot prompt, no search.
    [$candidate, $snapshotCount, $slots, $shownNumber] = $this->resolveOrdinal(
     $merchant, $conversation, $slots, $history, $bareOrdinal);
    if ($candidate) {
     $ordinalProductId = $candidate->id;
     $extraction['product_id'] = $candidate->id;
     $extraction['selected_product_id'] = $candidate->id;
     $extraction['selected_number'] = $shownNumber;
     $slots['_selected_product_id'] = $candidate->id;
     if (!$order) { $slots['product_id'] = $candidate->id; $slots['quantity'] = 1; }
     $slots['_pending_question'] = 'quantity';
     $type = 'catalog'; $extraction['intent_type'] = 'catalog';
     $extraction['catalog_action'] = 'select';
     $currentExplicit = false; $captureAllowed = false;
    } else {
     $type = 'catalog'; $extraction['intent_type'] = 'catalog';
     $extraction['catalog_action'] = 'ordinal_invalid';
     $extraction['ordinal_snapshot_count'] = $snapshotCount;
     $currentExplicit = false; $captureAllowed = false;
    }
   }
   // CONFIRMING (cancel pending) / HANDOFF: bare number selects
   // nothing and confirms nothing; handle() re-asks / stays paused.
  } elseif ($ordinal !== null && $currentExplicit
   && in_array($type, ['order', 'confirm'], true)) {
   // Explicit ordinal order ("Order for 4th").
   [$candidate, $snapshotCount, $slots] = $this->resolveOrdinal(
    $merchant, $conversation, $slots, $history, $ordinal);
   if ($candidate) {
    $ordinalProductId = $candidate->id;
    $extraction['product_id'] = $candidate->id;
    unset($slots['_pending_question']);
    $type = 'order'; $extraction['intent_type'] = 'order';
   } else {
    $type = 'catalog'; $extraction['intent_type'] = 'catalog';
    $extraction['catalog_action'] = 'ordinal_invalid';
    $extraction['ordinal_snapshot_count'] = $snapshotCount;
    $currentExplicit = false; $captureAllowed = false;
   }
  }
  $latestText = trim((string) (collect($history)->where('role', 'user')
   ->last()['body'] ?? ''));
  // Short search-like turn while catalog is on screen ("Pain relif",
  // "Spray type kichu nai") is browsing, even if history has order
  // intent. Question words about charges/price stay questions.
  // Slot turn inside an in-progress collection (name/phone/address
  // after a quantity answer, no order word in history): ordering,
  // not a question for the AI.
  if ($collecting && $prevMode === 'ORDERING' && $type === 'question'
   && (!empty($extraction['customer_name']) || !empty($extraction['phone'])
    || !empty($extraction['address']) || !empty($extraction['product_id']))) {
   $type = 'order'; $extraction['intent_type'] = 'order';
   $extraction['intent'] = true; $captureAllowed = true;
  }
  $catalogSearch = !empty($slots['_catalog_active']) && !$currentExplicit
   && !$cancelPending && $bareOrdinal === null
   && in_array($type, ['question', 'order'], true)
   && count(preg_split('/\s+/u', $latestText)) <= 5
   && !preg_match('/charge|delivery|dam koto|price koto|koto taka|discount|cancel/iu', $latestText);
  if ($catalogSearch) {
   $type = 'catalog'; $extraction['intent_type'] = 'catalog';
   if (in_array(mb_strtolower($latestText),
    ['more', 'aro', 'আরো', 'next', 'aro dekhan'], true)) {
    $extraction['catalog_action'] = 'more';
   } else {
    $extraction['catalog_search'] = true;
   }
   $captureAllowed = false;
  }
  $browsing = in_array($type, ['catalog', 'greeting'], true);
  if ($browsing) {
   // Browsing/greeting clears any pending confirmation; slots kept
   // so an explicit order turn later resumes collection. A pending
   // quantity question lapses too, unless this turn just asked it
   // (bare-ordinal selection).
   if (!in_array($extraction['catalog_action'] ?? null,
     ['select', 'quantity_invalid'], true)) {
    unset($slots['_pending_question']);
   }
   $captureAllowed = false;
   $collecting = false;
   $slots['_order_collecting'] = false;
   if ($conversation->pending_action) {
    $conversation->update(['pending_action' => null]);
    $conversation->pending_action = null;
   }
   $slots['_mode'] = 'BROWSING';
  } elseif (($conversation->handling_mode ?? 'ai') === 'human'
   || $type === 'handoff') {
   $slots['_mode'] = 'HANDOFF';
  } elseif (($conversation->pending_action['type'] ?? null)
    === 'cancel_confirmation'
   && in_array($type, ['confirm', 'cancel'], true)) {
   $slots['_mode'] = 'CONFIRMING';
  } elseif ($currentExplicit && in_array($type, ['order', 'confirm'], true)) {
   unset($slots['_pending_question']);
   $slots['_mode'] = 'ORDERING';
   $slots['_catalog_active'] = false;
   $collecting = true;
   $captureAllowed = true;
  } elseif ($collecting && $prevMode === 'ORDERING'
   && in_array($type, ['order', 'confirm'], true)) {
   $slots['_mode'] = 'ORDERING';
  } else {
   // A pending cancel confirmation keeps CONFIRMING until answered
   // or explicitly abandoned (browsing topic change above).
   $slots['_mode'] = $cancelPending ? 'CONFIRMING'
    : ($prevMode === 'CONFIRMING' ? 'BROWSING' : $prevMode);
  }
  $slots['_mode_at'] = now()->toIso8601String();
  $extraction['mode'] = $slots['_mode'];
  $extraction['capture_allowed'] = $captureAllowed
   && $slots['_mode'] === 'ORDERING';
  if ($boundary !== null && !$order) {
   // Fresh-order epoch after cancellation: only slots actually given
   // after the boundary may be used, however complete history looks.
   $extraction = $this->freshExtraction($merchant, $history,
    (int) $boundary, $extraction);
   if ($ordinalProductId) $extraction['product_id'] = $ordinalProductId;
   if (!empty($extraction['quantity_answered'])) {
    $extraction['quantity'] = $slots['quantity'] ?? $extraction['quantity'];
   }
   $extraction['capture_allowed'] = $captureAllowed;
   if (!$collecting) $slots = $this->clearedSlots($slots, (int) $boundary);
  }
  if (!$order && !$captureAllowed) {
   // Question/negotiate/etc., or slots with no explicit order turn:
   // never merge or persist remembered/history slots as a new order.
   // An in-progress collection is preserved for the next slot turn.
   $slots['_order_collecting'] = $collecting;
   if ($boundary !== null) $slots['_slots_boundary_message_id'] = (int) $boundary;
   // Browsing with an active order also lands here only when no order;
   // mode must persist regardless (handled by update below).
   if ($slots !== ($conversation->context_slots ?? [])) {
    $conversation->update(['context_slots' => $slots]);
    $conversation->context_slots = $slots;
   }
   return $extraction;
  }
  if ($browsing) {
   // Catalog turn: persist mode only, never touch order slots.
   if ($slots !== ($conversation->context_slots ?? [])) {
    $conversation->update(['context_slots' => $slots]);
    $conversation->context_slots = $slots;
   }
   return $extraction;
  }
  $known = array_merge($slots, $order ? array_filter([
   'customer_name' => $order->customer_name,
   'phone' => $order->customer_phone,
   'address' => $order->delivery_address,
  ]) : []);
  foreach (['product_id', 'customer_name', 'phone', 'address'] as $f) {
   if (empty($extraction[$f]) && !empty($known[$f])) $extraction[$f] = $known[$f];
  }
  // Explicit modify values are the newest truth for their slot.
  if (!empty($extraction['modify_address'])) $extraction['address'] = $extraction['modify_address'];
  if (!empty($extraction['modify_phone'])) $extraction['phone'] = $extraction['modify_phone'];
  $phone = DeterministicOrderExtractor::normalizePhone($extraction['phone'] ?? null);
  // A bare quantity answer ("2" after "koyta lagbe?") is not in
  // history extraction next turn; the persisted slot outranks the
  // default 1 until an explicit quantity replaces it.
  $quantity = $extraction['modify_quantity']
   ?? (!empty($extraction['quantity_answered'])
     || (int) ($extraction['quantity'] ?? 1) > 1
     ? ($extraction['quantity'] ?? null)
     : ($slots['quantity'] ?? $extraction['quantity'] ?? null));
  $extraction['quantity'] = $quantity;
  $new = array_filter([
   'product_id' => $extraction['product_id'] ?? null,
   'quantity' => $quantity,
   'customer_name' => trim((string) ($extraction['customer_name'] ?? '')) ?: null,
   'phone' => $phone,
   'address' => trim((string) ($extraction['address'] ?? '')) ?: null,
  ], fn ($v) => $v !== null && $v !== '');
  if ($order) {
   // Order row is authoritative; a stale value re-extracted from old
   // history must never overwrite a slot the customer already changed.
   $new = array_merge($new, array_filter([
    'customer_name' => $order->customer_name,
    'phone' => $order->customer_phone,
    'address' => $order->delivery_address,
   ]));
   if (!empty($extraction['modify_address'])) $new['address'] = trim($extraction['modify_address']);
   if (!empty($extraction['modify_phone'])) {
    $new['phone'] = DeterministicOrderExtractor::normalizePhone($extraction['modify_phone']) ?? $new['phone'];
   }
  }
  $merged = array_merge($slots, $new);
  $merged['_order_collecting'] = $collecting;
  if ($boundary !== null && !$order) {
   $merged['_slots_boundary_message_id'] = (int) $boundary;
  }
  if ($merged !== ($conversation->context_slots ?? [])) {
   $conversation->update(['context_slots' => $merged]);
   $conversation->context_slots = $merged;
  }
  return $extraction;
 }

 /** Order slots cleared; internal flags/boundary preserved. */
 private function clearedSlots(array $slots, ?int $boundary = null): array {
  $kept = array_filter($slots,
   fn ($v, $k) => str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_BOTH);
  $kept['_order_collecting'] = false;
  $kept['_mode'] = 'BROWSING';
  $kept['_mode_at'] = now()->toIso8601String();
  if ($boundary !== null) $kept['_slots_boundary_message_id'] = $boundary;
  return $kept;
 }
 private function cancelBoundary(Conversation $conversation, Order $order): int {
  $event = Message::where('conversation_id', $conversation->id)
   ->where('role', 'system')
   ->where(fn ($q) => $q->where(fn ($w) => $w
      ->where('order_id', $order->id)
      ->where('metadata->event', 'like', '%cancelled'))
    ->orWhere('body', 'like', "%Order #{$order->id} cancelled%"))
   ->latest('id')->first();
  if ($event) return (int) $event->id;
  return (int) (Message::where('conversation_id', $conversation->id)
   ->where('created_at', '<=', $order->updated_at)
   ->max('id') ?? 0);
 }
 /**
  * Replace history-wide slots with slots from turns after $boundary.
  * AI-filled values survive only if literally present after it.
  */
 private function freshExtraction(Merchant $merchant, array $history,
  int $boundary, array $extraction): array {
  $freshTurns = array_values(array_filter($history,
   fn ($t) => (int) ($t['id'] ?? 0) > $boundary));
  if (!$freshTurns) {
   foreach (['product_id', 'customer_name', 'phone', 'address'] as $f) {
    $extraction[$f] = null;
   }
   $extraction['quantity'] = 1;
   return $extraction;
  }
  $fresh = (new DeterministicOrderExtractor)->extract($merchant, $freshTurns);
  $freshText = implode("\n", array_map(fn ($t) => (string) ($t['body'] ?? ''),
   array_filter($freshTurns, fn ($t) => ($t['role'] ?? '') === 'user')));
  foreach (['customer_name', 'address'] as $f) {
   if (empty($fresh[$f]) && !empty($extraction[$f])
    && mb_stripos($freshText, trim((string) $extraction[$f])) !== false) {
    $fresh[$f] = $extraction[$f];
   }
  }
  if (empty($fresh['phone']) && !empty($extraction['phone'])
   && str_contains(preg_replace('/\D+/', '', $freshText),
    substr((string) $extraction['phone'], 1))) {
   $fresh['phone'] = $extraction['phone'];
  }
  if (empty($fresh['product_id']) && !empty($extraction['product_id'])) {
   $name = Product::where('tenant_id', $merchant->id)
    ->whereKey($extraction['product_id'])->value('name');
   if ($name && mb_stripos($freshText, $name) !== false) {
    $fresh['product_id'] = $extraction['product_id'];
   }
  }
  foreach (['product_id', 'quantity', 'customer_name', 'phone', 'address'] as $f) {
   $extraction[$f] = $fresh[$f] ?? null;
  }
  return $extraction;
 }

 public function handle(Merchant $merchant, Conversation $conversation,
  Message $visitor, array $history, array $extraction): array {
  $lang = $this->language($history);
  $type = $extraction['intent_type'] ?? 'question';
  if (($conversation->handling_mode ?? 'ai') === 'human') {
   return $this->humanPaused($merchant, $conversation, $visitor, $lang);
  }
  $pending = $conversation->pending_action;
  if (($pending['type'] ?? null) === 'cancel_confirmation'
   && $this->pendingExpired($pending)) {
   // Stale confirmation: a late "ha" may answer something else, so it
   // must never cancel. Customer can ask again for a fresh confirm.
   $this->setMode($conversation, 'BROWSING', ['pending_action' => null]);
   $pending = null;
   if (($extraction['response'] ?? null) === 'yes' && $type !== 'cancel') {
    return $this->handled($this->t($lang, 'cancel_expired'));
   }
  }
  if (($pending['type'] ?? null) === 'cancel_confirmation') {
   if (($extraction['bare_ordinal'] ?? null) !== null) {
    // A bare number is neither a selection nor a confirmation here.
    return $this->handled($this->t($lang, 'cancel_ask',
     ['id' => $pending['order_id'] ?? '']));
   }
   if (($extraction['response'] ?? null) === 'yes' || $type === 'cancel') {
    return $this->confirmCancel($merchant, $conversation, $visitor, $lang);
   }
   if (($extraction['response'] ?? null) === 'no') {
    $this->setMode($conversation, 'BROWSING', ['pending_action' => null]);
    return $this->handled($this->t($lang, 'kept'));
   }
   if (in_array($type, ['negotiate', 'modify', 'handoff'], true)) {
    // Customer changed topic; the unconfirmed cancel lapses.
    $conversation->update(['pending_action' => null]);
    $conversation->pending_action = null;
   }
  }
  if ($type === 'greeting') {
   // Smalltalk is browsing: no slot prompt, pending lapses, slots kept.
   if ($conversation->pending_action) {
    $conversation->update(['pending_action' => null]);
    $conversation->pending_action = null;
   }
   $this->setMode($conversation, 'BROWSING');
   return ['handled' => true,
    'reply' => $this->greetingReply($merchant, $conversation, $history, $extraction),
    'options' => in_array($extraction['greeting_kind'] ?? 'hello',
     ['thanks', 'bye'], true) ? [] : ['Bestseller']];
  }
  if (!empty($extraction['ordering_expired'])
   && in_array($type, ['order', 'confirm'], true)
   && empty($extraction['current_order_intent'])) {
   // Bare slot answer after the 30-min expiry: nothing placed, no
   // slot prompt; kept slots resume on an explicit order turn.
   return $this->handled($this->t($lang, 'ordering_paused'));
  }
  $awaiting = !empty($conversation->context_slots['_catalog_awaiting']);
  if ($type === 'catalog') {
   if ($conversation->pending_action) {
    $conversation->update(['pending_action' => null]);
    $conversation->pending_action = null;
   }
   return $this->catalog($merchant, $conversation, $history, $extraction);
  }
  if ($awaiting && in_array($type, ['question', 'negotiate'], true)
   && empty($extraction['current_order_intent'])) {
   return $this->catalog($merchant, $conversation, $history, $extraction);
  }
  $latest = mb_strtolower(trim((string) (collect($history)
   ->where('role', 'user')->last()['body'] ?? '')));
  if (in_array($latest, ['more', 'aro', 'আরো', 'next', 'aro dekhan'], true)
   && isset($conversation->context_slots['_catalog_offset'])) {
   return $this->catalog($merchant, $conversation, $history,
    $extraction + ['catalog_more' => true]);
  }
  return match ($type) {
   'handoff' => $this->handoff($merchant, $conversation, $visitor, $lang),
   'negotiate' => $this->negotiate($merchant, $conversation, $visitor, $lang, $extraction),
   'cancel' => $this->askCancel($merchant, $conversation, $lang),
   'modify' => $this->modify($merchant, $conversation, $visitor, $lang, $extraction),
   default => ['handled' => false, 'reply' => null],
  };
 }

 /** ORDERING with no turn for 30+ minutes is stale. */
 private function orderingStale(Conversation $conversation,
  array $slots, array $history): bool {
  $at = $slots['_mode_at'] ?? null;
  $when = null;
  if (is_string($at) && $at !== '') {
   try { $when = \Illuminate\Support\Carbon::parse($at); }
   catch (\Throwable) { $when = null; }
  }
  if ($when === null) {
   // Legacy ORDERING without a mode timestamp: last turn before the
   // current message is the activity time.
   $currentId = (int) (collect($history)->last()['id'] ?? 0);
   $when = Message::where('conversation_id', $conversation->id)
    ->when($currentId > 0, fn ($q) => $q->where('id', '<', $currentId))
    ->latest('id')->value('created_at');
   $when = $when ? \Illuminate\Support\Carbon::parse($when) : null;
  }
  return $when !== null && $when->lte(now()->subMinutes(30));
 }
 /**
  * Resolve an ordinal against the last shown list snapshot only.
  * Displayed number wins ("9th" on a 6-10 page); otherwise position
  * in the shown list. Returns [?Product, snapshotCount, slots];
  * null product = out of bounds / unavailable / no list shown.
  */
 private function resolveOrdinal(Merchant $merchant,
  Conversation $conversation, array $slots, array $history,
  int $ordinal): array {
  $snapshot = array_values(array_map('intval',
   $slots['_last_shown_product_ids'] ?? []));
  if ($snapshot === []) {
   // List shown before snapshots existed (or snapshot lost):
   // reconstruct it from the last assistant numbered list.
   [$snapshot, $numbers] = $this->reconstructSnapshot(
    $merchant, $conversation, $history);
   if ($snapshot !== []) {
    $slots['_last_shown_product_ids'] = $snapshot;
    $slots['_last_shown_numbers'] = $numbers;
   }
  }
  $numbers = array_values(array_map('intval',
   $slots['_last_shown_numbers'] ?? []));
  $idx = array_search($ordinal, $numbers, true);
  if ($idx === false && $ordinal >= 1 && $ordinal <= count($snapshot)) {
   $idx = $ordinal - 1;
  }
  $candidate = $idx !== false
   ? Product::where('tenant_id', $merchant->id)->find($snapshot[$idx])
   : null;
  if (!$candidate || !$candidate->is_active
   || !$candidate->isOrderable(1)) {
   return [null, count($snapshot), $slots, $ordinal];
  }
  return [$candidate, count($snapshot), $slots,
   $numbers[$idx] ?? $ordinal];
 }
 /**
  * Rebuild the shown-list snapshot from the last assistant numbered
  * list ("4. Complete Oral Care Set — 999.00 (In stock)"). Tenant
  * products only, exact/prefix name match; returns [ids, numbers].
  */
 private function reconstructSnapshot(Merchant $merchant,
  Conversation $conversation, array $history): array {
  $products = $merchant->products()->get()
   ->sortByDesc(fn ($p) => mb_strlen($p->name))->values();
  if ($products->isEmpty()) return [[], []];
  $bodies = Message::where('tenant_id', $merchant->id)
   ->where('conversation_id', $conversation->id)
   ->where('role', 'assistant')->latest('id')->limit(20)
   ->pluck('body')->all();
  foreach (array_reverse($history) as $turn) {
   if (($turn['role'] ?? '') === 'model') $bodies[] = (string) $turn['body'];
  }
  foreach (array_unique($bodies) as $body) {
   $found = [];
   foreach (preg_split('/\R/', (string) $body) as $line) {
    if (!preg_match('/^\s*(\d{1,2})[.)]\s+(.+)$/u', $line, $m)) continue;
    $number = (int) $m[1]; $rest = trim($m[2]);
    if (isset($found[$number])) continue;
    foreach ($products as $product) {
     if (mb_stripos($rest, $product->name) === 0) {
      $found[$number] = $product->id; break;
     }
    }
   }
   if ($found !== []) {
    ksort($found);
    return [array_values($found), array_keys($found)];
   }
  }
  return [[], []];
 }
 private function greetingReply(Merchant $merchant,
  Conversation $conversation, array $history, array $x): string {
  $latest = trim((string) (collect($history)->where('role', 'user')
   ->last()['body'] ?? ''));
  $lang = preg_match('/\p{Bengali}/u', $latest) ? 'bn'
   : (preg_match('/kemon|ki khobor|dhonnobad|assalamu|salam|allah hafez/i', $latest)
     ? 'banglish' : 'en');
  $ask = ['bn' => 'কোন পণ্য খুঁজছেন? নাম লিখুন, বা Bestseller চাপুন।',
   'banglish' => 'Kon product khujchen? Nam likhun, ba Bestseller tap korun.',
   'en' => 'What product are you looking for? Type a name, or tap Bestseller.'][$lang];
  $reply = match ($x['greeting_kind'] ?? 'hello') {
   'salam' => 'Wa alaikum assalam! '.$ask,
   'how_are_you' => ['bn' => 'আলহামদুলিল্লাহ, ভালো আছি। ',
     'banglish' => 'Alhamdulillah, valo achi. ',
     'en' => "I'm well, thanks! "][$lang].$ask,
   'thanks' => ['bn' => 'স্বাগতম! আর কিছু লাগবে?',
     'banglish' => 'Shagotom! Aro kichu lagbe?',
     'en' => "You're welcome! Anything else you need?"][$lang],
   'bye' => ['bn' => 'আল্লাহ হাফেজ!', 'banglish' => 'Allah hafez!',
     'en' => 'Goodbye!'][$lang],
   default => ['bn' => 'হ্যালো! ', 'banglish' => 'Hello! ',
     'en' => 'Hello! '][$lang].$ask,
  };
  $order = ConversationState::activeOrder($merchant, $conversation);
  if ($order && in_array($x['greeting_kind'] ?? 'hello',
   ['hello', 'salam', 'how_are_you'], true)) {
   $reply .= "\n".['bn' => "আপনার অর্ডার #{$order->id} ({$order->status}) আছে।",
    'banglish' => "Apnar order #{$order->id} ({$order->status}) ache.",
    'en' => "Your order #{$order->id} is {$order->status}."][$lang];
  }
  return $reply;
 }
 private function catalog(Merchant $merchant, Conversation $conversation,
  array $history, array $x): array {
  $latest = trim((string) (collect($history)->where('role', 'user')->last()['body'] ?? ''));
  // A bare ordinal carries no language; use the conversation's.
  $langText = ($x['bare_ordinal'] ?? null) !== null
   ? implode("\n", array_map(fn ($t) => (string) ($t['body'] ?? ''),
     array_filter($history, fn ($t) => ($t['role'] ?? '') === 'user')))
   : $latest;
  $lang = preg_match('/\p{Bengali}/u', $langText) ? 'bn'
   : (preg_match('/\b(ki|ache|dekhan|aro|guchiye|porishkar|khujchi|dam|kichu|nai|chan|relif|deu|abr|boltecho|tumi|koro|lagbe|koyta)\b/i', $langText)
     ? 'banglish' : 'en');
  $action = $x['catalog_action'] ?? null; // UI payload wins over text
  if ($action === 'more') $x['catalog_more'] = true;
  $slots = $conversation->context_slots ?? [];
  $base = $merchant->products()->where('is_active', true)
   ->where('availability_status', '!=', 'out_of_stock'); // hidden in browse
  if ($action === 'select') {
   // Bare-ordinal selection: details + order/quantity ask only.
   // No order created, no slot prompt; the quantity question is
   // pending in context_slots for the next turn's guard.
   $product = Product::where('tenant_id', $merchant->id)
    ->find($x['selected_product_id'] ?? 0);
   if (!$product) {
    return ['handled' => true, 'options' => ['Bestseller'],
     'reply' => ['bn' => 'আগে list দেখুন, তারপর নম্বর দিয়ে বেছে নিন।',
      'banglish' => 'Age list dekhun, tarpor number diye beche nin.',
      'en' => 'Please see the list first, then choose by its number.'][$lang]];
   }
   $lines = $this->productLines(collect([$product]), $lang,
    (int) ($x['selected_number'] ?? $x['bare_ordinal'] ?? 1));
   if (!empty($product->description)) {
    $lines[] = mb_substr(trim($product->description), 0, 200);
   }
   $lines[] = ['bn' => 'অর্ডার করতে চান? কয়টা লাগবে?',
    'banglish' => 'Order korte chan? Koyta lagbe?',
    'en' => 'Would you like to order it? How many do you need?'][$lang];
   return ['handled' => true, 'reply' => implode("\n", $lines),
    'options' => ['Order', 'Bestseller']];
  }
  if ($action === 'quantity_invalid') {
   return ['handled' => true, 'options' => [],
    'reply' => ['bn' => 'কয়টা লাগবে, 1 থেকে 100-এর মধ্যে একটা সংখ্যা বলুন।',
     'banglish' => 'Koyta lagbe, 1 theke 100 er moddhe ekta number bolun.',
     'en' => 'How many do you need? Please give a number from 1 to 100.'][$lang]];
  }
  if (in_array($action, ['budget_ask', 'search_ask'], true)) {
   // 31+ menu choices 2/3: ask the narrowing question, stay awaiting.
   $slots['_catalog_awaiting'] = true;
   $slots['_catalog_active'] = true;
   $slots['_mode'] = 'BROWSING';
   $conversation->update(['context_slots' => $slots]);
   $conversation->context_slots = $slots;
   $reply = $action === 'budget_ask'
    ? ['bn' => 'Budget কত? যেমন: budget 500',
       'banglish' => 'Budget koto? Jemon: budget 500',
       'en' => 'What is your budget? E.g. budget 500'][$lang]
    : ['bn' => 'কোন ধরনের পণ্য খুঁজছেন? নাম/category লিখুন।',
       'banglish' => 'Kon dhoroner product khujchen? Nam/category likhun.',
       'en' => 'What type of product are you looking for? Type a name or category.'][$lang];
   return ['handled' => true, 'reply' => $reply, 'options' => ['Bestseller']];
  }
  if ($action === 'ordinal_invalid') {
   $count = (int) ($x['ordinal_snapshot_count'] ?? 0);
   $reply = $count > 0
    ? ['bn' => "ওই নম্বরের পণ্য এই list-এ নেই। 1 থেকে {$count}-এর মধ্যে একটা বেছে নিন, যেমন \"Order for 1st\"।",
       'banglish' => "Oi number er product ei list e nei. 1 theke {$count} er moddhe ekta beche nin, jemon \"Order for 1st\".",
       'en' => "That number is not in this list. Please choose from 1 to {$count}, e.g. \"Order for 1st\"."][$lang]
    : ['bn' => 'আগে list দেখুন, তারপর নম্বর দিয়ে order করুন।',
       'banglish' => 'Age list dekhun, tarpor number diye order korun.',
       'en' => 'Please see the list first, then order by its number.'][$lang];
   return ['handled' => true, 'reply' => $reply,
    'options' => ['Bestseller']];
  }
  // Repeat/clarify: show exactly the last shown snapshot again.
  if (in_array($action, ['repeat', 'clarify'], true)
   && !empty($slots['_last_shown_product_ids'])) {
   $byId = (clone $base)->whereIn('id', $slots['_last_shown_product_ids'])
    ->get()->keyBy('id');
   $products = collect($slots['_last_shown_product_ids'])
    ->map(fn ($id) => $byId->get((int) $id))->filter()->values();
   if ($products->isNotEmpty()) {
    $slots['_last_shown_product_ids'] = $products->pluck('id')->all();
    $slots['_last_shown_numbers'] = range(1, $products->count());
    $slots['_catalog_active'] = true;
    $slots['_mode'] = 'BROWSING';
    $conversation->update(['context_slots' => $slots]);
    $conversation->context_slots = $slots;
    $heading = $action === 'clarify'
     ? ['bn' => 'দুঃখিত, সহজ করে বলছি — এই পণ্যগুলো আছে:',
        'banglish' => 'Sorry, sohoj kore bolchi — ei product gula ache:',
        'en' => 'Sorry, let me say it simply — here are the products:'][$lang]
     : ['bn' => 'আবার list দিলাম:', 'banglish' => 'Abar list dilam:',
        'en' => 'Here is the list again:'][$lang];
    return ['handled' => true,
     'reply' => $heading."\n".implode("\n",
      $this->productLines($products, $lang)),
     'options' => ['Bestseller']];
   }
  }
  $total = (clone $base)->count();
  $filter = $slots['_catalog_filter'] ?? null;
  $offset = !empty($x['catalog_more']) ? (int) ($slots['_catalog_offset'] ?? 0) : 0;
  if (empty($x['catalog_more']) && empty($x['catalog_apology'])) {
   $filter = null; $offset = 0;
  }
  // Narrowing answers after the 31+ prompt, or free-text search.
  $query = $base;
  $budget = null;
  if (preg_match('/(?:budget|under|below|moddhe|vitore|এর মধ্যে|নিচে)\s*[:]?'
    .'\s*(\d+(?:\.\d+)?)/iu', DeterministicOrderExtractor::banglaDigits($latest), $m)
   || preg_match('/(\d+(?:\.\d+)?)\s*(?:taka|tk|টাকা)?\s*(?:moddhe|vitore|under|below)/iu',
    DeterministicOrderExtractor::banglaDigits($latest), $m)) {
   $budget = $m[1];
  }
  $bestseller = $action === 'bestseller'
   || (bool) preg_match('/best ?seller|popular|beshi bikri|সেরা|জনপ্রিয়/iu', $latest);
  $searchWords = array_values(array_filter(
   preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($latest)),
   fn ($w) => mb_strlen($w) >= 3 && !in_array($w, ['catalog','gimme','show',
    'product','products','messy','ache','dekhan','price','list','bestseller',
    'budget','under','more','aro','search','khujchi','type','kichu','nai',
    'chan','relif','relief','best','seller','popular','tumi','suggest',
    'recommend','koro','koren','deu','dao','den','abr','abar','again',
    'boltecho','bolcho','talika','other','options','option','anything',
    'else','order','for'], true)));
  if ($action === 'other' && empty($x['catalog_more'])) {
   $exclude = array_values(array_map('intval',
    $slots['_last_shown_product_ids'] ?? []));
   $filter = ['other' => $exclude];
   $query = $query->whereNotIn('id', $exclude ?: [0])->orderBy('name');
  } elseif ($action === 'suggest' && !$searchWords) {
   $filter = ['bestseller' => true];
   $query = $query->withCount(['orderItems as sold' => fn ($q) =>
     $q->whereHas('order', fn ($o) => $o->where('status', '!=', 'cancelled'))])
    ->orderByDesc('sold')->orderBy('name');
  } elseif ($budget !== null) {
   $filter = ['budget' => $budget];
   $query = $query->where('price', '<=', $budget)->orderBy('price');
  } elseif ($bestseller) {
   $filter = ['bestseller' => true];
   $query = $query->withCount(['orderItems as sold' => fn ($q) =>
     $q->whereHas('order', fn ($o) => $o->where('status', '!=', 'cancelled'))])
    ->orderByDesc('sold')->orderBy('name');
  } elseif ($searchWords && empty($x['catalog_more'])
   && (($slots['_catalog_awaiting'] ?? false)
    || !empty($x['catalog_search']) || $action === 'search'
    || $action === 'suggest'
    || !empty($slots['_catalog_active']))) {
   $filter = ['search' => implode(' ', $searchWords)];
   $query = $query->where(fn ($q) => collect($searchWords)->each(
    fn ($w) => $q->orWhere('name', 'like', "%{$w}%")
     ->orWhere('description', 'like', "%{$w}%")))->orderBy('name');
  } elseif (is_array($filter) && isset($filter['other'])) {
   $query = $query->whereNotIn('id', $filter['other'] ?: [0])
    ->orderBy('name');
  } elseif (is_array($filter) && isset($filter['budget'])) {
   $query = $query->where('price', '<=', $filter['budget'])->orderBy('price');
  } elseif (is_array($filter) && isset($filter['search'])) {
   $words = explode(' ', $filter['search']);
   $query = $query->where(fn ($q) => collect($words)->each(
    fn ($w) => $q->orWhere('name', 'like', "%{$w}%")
     ->orWhere('description', 'like', "%{$w}%")))->orderBy('name');
  } else {
   $query = $query->orderBy('name');
  }
  $matched = (clone $query)->count();
  // 31+ and not narrowed yet: ask first, never dump.
  if ($total >= 31 && $filter === null && empty($x['catalog_more'])) {
   $slots['_catalog_awaiting'] = true;
   $slots['_catalog_active'] = true;
   $slots['_mode'] = 'BROWSING';
   $slots['_catalog_offset'] = 0;
   $slots['_last_shown_product_ids'] = [];
   $slots['_last_shown_numbers'] = [];
   $conversation->update(['context_slots' => $slots]);
   $conversation->context_slots = $slots;
   $ask = ['bn' => "আমাদের {$total}টি পণ্য আছে। কোনটা দেখতে চান?\n"
     ."1. Bestseller\n2. Budget অনুযায়ী (যেমন: budget 500)\n"
     ."3. Category/নাম লিখে search করুন",
    'banglish' => "Amader {$total} ta product ache. Konta dekhte chan?\n"
     ."1. Bestseller\n2. Budget onujayi (jemon: budget 500)\n"
     ."3. Category/nam likhe search korun",
    'en' => "We have {$total} products. What would you like to see?\n"
     ."1. Bestsellers\n2. By budget (e.g. budget 500)\n"
     ."3. Search by category or name"][$lang];
   if (!empty($x['catalog_apology'])) {
    $ask = ['bn' => 'দুঃখিত, আগেরটা পরিষ্কার ছিল না।',
     'banglish' => 'Sorry, ager ta porishkar chilo na.',
     'en' => 'Sorry about that — here it is clearly.'][$lang]."\n".$ask;
   }
   return ['handled' => true, 'reply' => $ask,
    'options' => ['Bestseller', 'Budget', 'Search']];
  }
  if ($offset >= $matched) $offset = 0;
  $products = $query->offset($offset)->limit(5)->get();
  $slots['_catalog_offset'] = $offset + $products->count();
  $slots['_catalog_filter'] = $filter;
  $slots['_catalog_awaiting'] = false;
  $slots['_catalog_active'] = true;
  $slots['_mode'] = 'BROWSING';
  $slots['_last_shown_product_ids'] = $products->pluck('id')->all();
  $slots['_last_shown_numbers'] = $products->isEmpty() ? []
   : range($offset + 1, $offset + $products->count());
  $conversation->update(['context_slots' => $slots]);
  $conversation->context_slots = $slots;
  $lines = [];
  if (!empty($x['catalog_apology'])) {
   $lines[] = ['bn' => 'দুঃখিত, আগেরটা পরিষ্কার ছিল না।',
    'banglish' => 'Sorry, ager ta porishkar chilo na.',
    'en' => 'Sorry about that — here it is clearly.'][$lang];
  }
  $lines[] = ['bn' => 'আমাদের পণ্যগুলো:', 'banglish' => 'Amader product gula:',
   'en' => 'Here is our catalog:'][$lang];
  foreach ($this->productLines($products, $lang, $offset + 1) as $line) {
   $lines[] = $line;
  }
  if ($products->isEmpty()) {
   $lines[] = ['bn' => 'মিলিয়ে কিছু পাইনি। অন্য নাম/category লিখুন।',
    'banglish' => 'Miliye kichu paini. Onno nam/category likhun.',
    'en' => 'No matches. Try another name or category.'][$lang];
  } else {
   $more = $offset + $products->count() < $matched;
   $lines[] = ['bn' => 'কোন ধরনের পণ্য খুঁজছেন? নাম লিখে search করুন'
     .($more ? ', বা আরো দেখতে "আরো" লিখুন।' : '।'),
    'banglish' => 'Kon dhoroner product khujchen? Nam likhe search korun'
     .($more ? ', ba aro dekhte "aro" likhun.' : '.'),
    'en' => 'What type of product are you looking for? Type a name to search'
     .($more ? ', or reply "more" for the next ones.' : '.')][$lang];
  }
  $options = [];
  if ($offset + $products->count() < $matched) $options[] = 'More';
  $options[] = 'Bestseller';
  return ['handled' => true, 'reply' => implode("\n", $lines),
   'options' => $options];
 }

 private function productLines($products, string $lang, int $start = 1): array {
  $stock = ['bn' => ['in_stock' => 'স্টকে আছে', 'low_stock' => 'অল্প আছে'],
   'banglish' => ['in_stock' => 'In stock', 'low_stock' => 'Low stock'],
   'en' => ['in_stock' => 'In stock', 'low_stock' => 'Low stock']][$lang];
  $lines = [];
  foreach (array_values($products->all()) as $i => $p) {
   $lines[] = ($start + $i).'. '.$p->name.' — '
    .number_format((float) $p->price, 2)
    .' ('.($stock[$p->availability_status] ?? $p->availability_status).')';
  }
  return $lines;
 }
 private function setMode(Conversation $conversation, string $mode,
  array $extra = []): void {
  $slots = $conversation->context_slots ?? [];
  $slots['_mode'] = $mode;
  $slots['_mode_at'] = now()->toIso8601String();
  $conversation->update($extra + ['context_slots' => $slots]);
  $conversation->context_slots = $slots;
  foreach ($extra as $k => $v) $conversation->$k = $v;
 }
 private function handled(?string $reply): array {
  return ['handled' => true, 'reply' => $reply];
 }

 private function humanPaused(Merchant $merchant, Conversation $conversation,
  Message $visitor, string $lang): array {
  // Human takeover: persist only, send nothing (the handoff ack, when
  // the customer asked for a human, was already sent by handoff()).
  // The system marker
  // doubles as the reply row so duplicate deliveries stay deduped.
  Message::firstOrCreate(
   ['conversation_id' => $conversation->id,
    'client_message_id' => 'reply:'.$visitor->id],
   ['tenant_id' => $merchant->id, 'role' => 'system',
    'body' => 'AI paused (human handling); customer message saved for the merchant.',
    'channel' => $conversation->channel ?? 'website',
    'delivery_status' => 'skipped']);
  if ($conversation->status !== 'waiting_merchant') {
   $conversation->update(['status' => 'waiting_merchant']);
  }
  return $this->handled(null);
 }

 private function handoff(Merchant $merchant, Conversation $conversation,
  Message $visitor, string $lang): array {
  DB::transaction(function () use ($merchant, $conversation, $visitor) {
   $c = Conversation::where('tenant_id', $merchant->id)
    ->lockForUpdate()->findOrFail($conversation->id);
   $slots = $c->context_slots ?? [];
   $slots['_human_ack_sent'] = true;
   $slots['_mode'] = 'HANDOFF';
   $c->update(['handling_mode' => 'human', 'status' => 'waiting_merchant',
    'context_slots' => $slots]);
   $conversation->forceFill($c->only(['handling_mode', 'status', 'context_slots']));
   $this->systemEvent($merchant, $conversation, $visitor, 'handoff',
    'Customer asked for a human; AI paused, merchant handling.');
   AuditLog::record($merchant->id, 'conversation.handoff', $conversation,
    ['channel' => $conversation->channel]);
  });
  return $this->handled($this->t($lang, 'handoff_ack'));
 }

 private function askCancel(Merchant $merchant, Conversation $conversation,
  string $lang): array {
  $order = ConversationState::activeOrder($merchant, $conversation);
  if (!$order) return $this->handled($this->t($lang, 'no_active_order'));
  // Never cancel on the first ask (conditional or not): explicit
  // confirmation first, executed by confirmCancel().
  $pending = ['type' => 'cancel_confirmation', 'order_id' => $order->id,
   'created_at' => now()->toIso8601String()];
  $this->setMode($conversation, 'CONFIRMING', ['pending_action' => $pending]);
  return $this->handled($this->t($lang, 'cancel_ask', ['id' => $order->id]));
 }

 private function confirmCancel(Merchant $merchant, Conversation $conversation,
  Message $visitor, string $lang): array {
  $orderId = $conversation->pending_action['order_id'] ?? null;
  $cancelled = DB::transaction(function () use ($merchant, $conversation, $visitor, $orderId) {
   $order = Order::where('tenant_id', $merchant->id)
    ->where('conversation_id', $conversation->id)
    ->lockForUpdate()->find($orderId);
   $conversation->update(['pending_action' => null]);
   $conversation->pending_action = null;
   // This path only: customer-confirmed cancellation may move
   // pending AND confirmed orders to cancelled. Merchant status API
   // transitions (Order::TRANSITIONS) are unchanged.
   if (!$order || !in_array($order->status, ['pending', 'confirmed'], true)) {
    return null;
   }
   $from = $order->status;
   $order->update(['status' => 'cancelled']);
   // Clear remembered order slots: a later question/negotiation must
   // not recreate this order from context. Boundary = confirm turn.
   $slots = $this->clearedSlots($conversation->context_slots ?? [],
    (int) $visitor->id);
   $slots['_mode'] = 'BROWSING';
   $slots['_catalog_active'] = false;
   $conversation->update(['context_slots' => $slots]);
   $conversation->context_slots = $slots;
   $this->systemEvent($merchant, $conversation, $visitor, 'order_cancelled',
    "Order #{$order->id} cancelled after customer confirmation.", $order,
    ['from_status' => $from]);
   AuditLog::record($merchant->id, 'order.cancelled_by_customer', $order,
    ['from' => $from, 'channel' => $conversation->channel]);
   return $order;
  });
  return $this->handled($cancelled
   ? $this->t($lang, 'cancelled', ['id' => $cancelled->id])
   : $this->t($lang, 'no_active_order'));
 }

 private function negotiate(Merchant $merchant, Conversation $conversation,
  Message $visitor, string $lang, array $x): array {
  $order = ConversationState::activeOrder($merchant, $conversation);
  if (!$order) return ['handled' => false, 'reply' => null]; // pre-order: AI/capture
  $limit = (string) ($merchant->ai_waive_limit ?? '0.00');
  if (($x['negotiate_kind'] ?? null) === 'discount') {
   return $this->negotiateDiscount($merchant, $conversation, $visitor, $lang, $order, $limit, $x);
  }
  // Free delivery (default negotiate kind).
  if (bccomp((string) $order->delivery_charge, '0', 2) === 0) {
   return $this->handled($this->t($lang, 'already_free',
    ['id' => $order->id, 'total' => (string) $order->due_amount]));
  }
  $threshold = $merchant->free_delivery_threshold;
  $thresholdMet = $threshold !== null
   && bccomp((string) $order->subtotal, (string) $threshold, 2) >= 0;
  $waive = (string) $order->delivery_charge;
  if ($thresholdMet || bccomp($waive, $limit, 2) <= 0) {
   $order = DB::transaction(function () use ($merchant, $conversation, $visitor, $order, $waive) {
    $o = $this->lockOrder($merchant, $conversation, $order->id);
    if (bccomp((string) $o->delivery_charge, '0', 2) > 0) {
     $o->delivery_charge = '0.00';
     $this->recalc($o);
     $o->save();
     $this->systemEvent($merchant, $conversation, $visitor, 'delivery_waived',
      "Delivery charge {$waive} waived on order #{$o->id}; new total {$o->due_amount}.",
      $o, ['waived' => $waive]);
     AuditLog::record($merchant->id, 'order.delivery_waived', $o,
      ['waived' => $waive, 'due_amount' => (string) $o->due_amount]);
    }
    return $o;
   });
   return $this->handled($this->t($lang, 'waived',
    ['id' => $order->id, 'total' => (string) $order->due_amount]));
  }
  $this->setPendingCancel($conversation, $order, 'negotiate_declined');
  $reason = $threshold !== null
   ? $this->t($lang, 'decline_free_threshold',
     ['threshold' => (string) $threshold, 'subtotal' => (string) $order->subtotal])
   : $this->t($lang, 'decline_free', ['amount' => $waive]);
  return $this->handled($reason."\n".$this->t($lang, 'keep_or_cancel'));
 }

 private function negotiateDiscount(Merchant $merchant, Conversation $conversation,
  Message $visitor, string $lang, Order $order, string $limit, array $x): array {
  $requested = $x['requested_discount'] ?? null;
  if ($requested === null) {
   return $this->handled($this->t($lang, 'ask_discount_amount'));
  }
  if (bccomp((string) $order->discount, $requested, 2) >= 0) {
   return $this->handled($this->t($lang, 'already_discount',
    ['id' => $order->id, 'discount' => (string) $order->discount,
     'total' => (string) $order->due_amount]));
  }
  if (bccomp($requested, $limit, 2) > 0) {
   $this->setPendingCancel($conversation, $order, 'negotiate_declined');
   $reason = $this->t($lang, 'decline_discount',
    ['requested' => $requested, 'limit' => $limit]);
   return $this->handled($reason."\n".$this->t($lang, 'keep_or_cancel'));
  }
  // Set (not add) the discount: repeating the same ask is idempotent.
  $applied = bccomp($requested, (string) $order->subtotal, 2) > 0
   ? (string) $order->subtotal : $requested;
  $order = DB::transaction(function () use ($merchant, $conversation, $visitor, $order, $applied) {
   $o = $this->lockOrder($merchant, $conversation, $order->id);
   if (bccomp((string) $o->discount, $applied, 2) < 0) {
    $o->discount = $applied;
    $this->recalc($o);
    $o->save();
    $this->systemEvent($merchant, $conversation, $visitor, 'discount_applied',
     "Discount {$applied} applied on order #{$o->id}; new total {$o->due_amount}.",
     $o, ['discount' => $applied]);
    AuditLog::record($merchant->id, 'order.discount_applied', $o,
     ['discount' => $applied, 'due_amount' => (string) $o->due_amount]);
   }
   return $o;
  });
  return $this->handled($this->t($lang, 'discount_applied',
   ['id' => $order->id, 'discount' => (string) $order->discount,
    'total' => (string) $order->due_amount]));
 }

 private function modify(Merchant $merchant, Conversation $conversation,
  Message $visitor, string $lang, array $x): array {
  $order = ConversationState::activeOrder($merchant, $conversation);
  if (!$order) return ['handled' => false, 'reply' => null]; // slots already merged
  $address = !empty($x['modify_address']) && mb_strlen(trim($x['modify_address'])) >= 10
   ? trim($x['modify_address']) : null;
  $phone = DeterministicOrderExtractor::normalizePhone($x['modify_phone'] ?? null);
  $qty = $x['modify_quantity'] ?? null;
  if (!empty($x['modify_phone_invalid'])
   || (!empty($x['modify_phone']) && !$phone)) {
   // Attempted phone change with an invalid number: reject clearly,
   // keep the old number, apply no partial change.
   return $this->handled($this->t($lang, 'invalid_phone',
    ['phone' => (string) $order->customer_phone]));
  }
  if (!$address && !$phone && !$qty) return ['handled' => false, 'reply' => null];
  $result = DB::transaction(function () use ($merchant, $conversation, $visitor, $order, $address, $phone, $qty, $x) {
   $o = $this->lockOrder($merchant, $conversation, $order->id);
   $changes = [];
   if ($address && $address !== $o->delivery_address) {
    $o->delivery_address = $address; $changes['address'] = $address;
   }
   if ($phone && $phone !== $o->customer_phone) {
    $o->customer_phone = $phone; $changes['phone'] = $phone;
   }
   if ($qty) {
    $item = $o->items->firstWhere('product_id', $x['product_id'] ?? null)
     ?? $o->items->first();
    if ($item && (int) $item->quantity !== (int) $qty) {
     $product = Product::where('tenant_id', $merchant->id)->find($item->product_id);
     if (!$product || !$product->isOrderable((int) $qty)) {
      return ['error' => 'stock', 'order' => $o, 'changes' => []];
     }
     // Server-side recalc from the snapshotted unit price.
     $item->update(['quantity' => (int) $qty,
      'line_total' => bcmul((string) $item->unit_price, (string) $qty, 2)]);
     $subtotal = '0.00';
     foreach ($o->items()->get() as $line) {
      $subtotal = bcadd($subtotal, (string) $line->line_total, 2);
     }
     $o->subtotal = $subtotal;
     // Crossing the free-delivery threshold frees delivery; a waived
     // charge is never silently re-added on a quantity change.
     $threshold = $merchant->free_delivery_threshold;
     if ($threshold !== null
      && bccomp((string) $o->subtotal, (string) $threshold, 2) >= 0) {
      $o->delivery_charge = '0.00';
     }
     if (bccomp((string) $o->discount, (string) $o->subtotal, 2) > 0) {
      $o->discount = (string) $o->subtotal;
     }
     $changes['quantity'] = (int) $qty;
    }
   }
   if (!$changes) return ['error' => null, 'order' => $o, 'changes' => []];
   $this->recalc($o);
   $o->save();
   $slots = array_merge($conversation->context_slots ?? [], array_filter([
    'address' => $changes['address'] ?? null,
    'phone' => $changes['phone'] ?? null,
    'quantity' => $changes['quantity'] ?? null]));
   $conversation->update(['context_slots' => $slots]);
   $conversation->context_slots = $slots;
   $this->systemEvent($merchant, $conversation, $visitor, 'order_modified',
    "Order #{$o->id} modified: ".implode(', ', array_keys($changes))
    ."; new total {$o->due_amount}.", $o,
    ['changes' => array_keys($changes)]);
   AuditLog::record($merchant->id, 'order.modified', $o,
    ['changes' => $changes, 'due_amount' => (string) $o->due_amount]);
   return ['error' => null, 'order' => $o->fresh('items'), 'changes' => $changes];
  });
  $o = $result['order'];
  if ($result['error'] === 'stock') {
   return $this->handled($this->t($lang, 'modify_stock'));
  }
  if (!$result['changes']) {
   return $this->handled($this->t($lang, 'already_set',
    ['id' => $o->id, 'total' => (string) $o->due_amount]));
  }
  $lines = [$this->t($lang, 'modified', ['id' => $o->id])];
  if (isset($result['changes']['address'])) $lines[] = $this->t($lang, 'new_address', ['address' => $o->delivery_address]);
  if (isset($result['changes']['phone'])) $lines[] = $this->t($lang, 'new_phone', ['phone' => $o->customer_phone]);
  if (isset($result['changes']['quantity'])) {
   foreach ($o->items as $i) $lines[] = "{$i->name} × {$i->quantity} — {$i->line_total}";
  }
  $lines[] = $this->t($lang, 'total', ['total' => (string) $o->due_amount]);
  return $this->handled(implode("\n", $lines));
 }

 private function pendingExpired(array $pending): bool {
  $at = $pending['created_at'] ?? null;
  if (!$at) return true; // no timestamp = cannot trust it
  try {
   return \Illuminate\Support\Carbon::parse($at)->lt(now()->subMinutes(30));
  } catch (\Throwable) {
   return true;
  }
 }
 private function setPendingCancel(Conversation $conversation, Order $order,
  string $reason): void {
  $pending = ['type' => 'cancel_confirmation', 'order_id' => $order->id,
   'reason' => $reason, 'created_at' => now()->toIso8601String()];
  $this->setMode($conversation, 'CONFIRMING', ['pending_action' => $pending]);
 }
 private function lockOrder(Merchant $merchant, Conversation $conversation,
  int $id): Order {
  return Order::where('tenant_id', $merchant->id)
   ->where('conversation_id', $conversation->id)
   ->whereIn('status', ['pending', 'confirmed'])
   ->with('items')->lockForUpdate()->findOrFail($id);
 }
 private function recalc(Order $o): void {
  $grand = bcadd(bcsub((string) $o->subtotal, (string) $o->discount, 2),
   bcadd((string) $o->delivery_charge, (string) $o->cod_fee, 2), 2);
  $o->grand_total = $grand;
  $o->total = $grand;
  $due = bcsub($grand, (string) $o->advance_paid, 2);
  $o->due_amount = bccomp($due, '0', 2) < 0 ? '0.00' : $due;
 }
 private function systemEvent(Merchant $merchant, Conversation $conversation,
  Message $visitor, string $event, string $body, ?Order $order = null,
  array $extra = []): void {
  // Linked to the order (order_id + metadata) whenever one is known,
  // so the inbox renders a card/timeline instead of parsing body text.
  OrderEventRecorder::record($merchant, $conversation, $order, $event, $body,
   "system:{$visitor->id}:{$event}", $extra);
 }
 private function language(array $history): string {
  $text = implode("\n", array_map(fn ($t) => (string) ($t['body'] ?? ''),
   array_filter($history, fn ($t) => ($t['role'] ?? '') === 'user')));
  if (preg_match('/\p{Bengali}/u', $text)) return 'bn';
  if (preg_match('/\b(ami|nam|thikana|kinbo|nite|chai|ache|koto|diben|pathan|koren|na dile)\b/i', $text)) {
   return 'banglish';
  }
  return 'en';
 }
 private function t(string $lang, string $key, array $vars = []): string {
  $s = [
   'bn' => [
    'waived' => '✅ অর্ডার #:id-তে ডেলিভারি চার্জ মাফ করা হয়েছে। নতুন মোট: :total',
    'already_free' => 'অর্ডার #:id-তে ডেলিভারি আগেই ফ্রি। মোট: :total',
    'discount_applied' => '✅ অর্ডার #:id-তে :discount ছাড় দেওয়া হয়েছে। নতুন মোট: :total',
    'already_discount' => 'অর্ডার #:id-তে আগেই :discount ছাড় আছে। মোট: :total',
    'decline_free_threshold' => 'দুঃখিত, ফ্রি ডেলিভারি :threshold বা তার বেশি অর্ডারে; আপনার সাবটোটাল :subtotal, তাই ডেলিভারি চার্জ মাফ করা যাচ্ছে না।',
    'decline_free' => 'দুঃখিত, :amount ডেলিভারি চার্জ মাফ করার সুযোগ নেই।',
    'decline_discount' => 'দুঃখিত, :requested ছাড় দেওয়া যাচ্ছে না; সর্বোচ্চ :limit পর্যন্ত সম্ভব।',
    'ask_discount_amount' => 'কত টাকা ছাড় চাচ্ছেন, বলুন তো?',
    'keep_or_cancel' => 'অর্ডারটা রাখবেন, নাকি cancel করবেন? Cancel করতে চাইলে স্পষ্ট করে confirm করুন।',
    'cancel_ask' => 'অর্ডার #:id cancel করতে চান? নিশ্চিত হলে "হ্যাঁ, confirm" লিখুন; না হলে "না" লিখুন।',
    'cancelled' => 'অর্ডার #:id cancel করা হয়েছে।',
    'kept' => 'ঠিক আছে, অর্ডারটা আগের মতোই থাকল।',
    'no_active_order' => 'Cancel করার মতো কোনো active অর্ডার নেই।',
    'cancel_expired' => 'Cancel confirm করার সময় পার হয়ে গেছে, অর্ডারটা আগের মতোই আছে। Cancel করতে চাইলে আবার বলুন।',
    'invalid_phone' => 'ওই mobile number-টা ঠিক মনে হচ্ছে না, তাই বদলানো হয়নি। আগের নম্বর :phone-ই আছে; সঠিক 11-digit নম্বর দিন।',
    'modified' => '✅ অর্ডার #:id update করা হয়েছে।',
    'already_set' => 'অর্ডার #:id-তে এটা আগেই সেট করা আছে। মোট: :total',
    'new_address' => 'নতুন ঠিকানা: :address',
    'new_phone' => 'নতুন নম্বর: :phone',
    'modify_stock' => 'দুঃখিত, ওই পরিমাণে stock নেই, তাই quantity বদলানো যাচ্ছে না।',
    'total' => 'মোট: :total',
    'ordering_paused' => 'আগের অর্ডারটা pause আছে, তাই কিছু place করিনি। আগে দেওয়া তথ্য দিয়ে continue করতে "order" বলুন, বা catalog চান।',
    'handoff_ack' => 'ঠিক আছে, দোকানের একজন মানুষ এখন থেকে reply দেবেন। একটু অপেক্ষা করুন।',
    'human_ack' => 'আপনার message পেয়েছি; দোকানের একজন মানুষ reply দেবেন।',
   ],
   'banglish' => [
    'waived' => '✅ Order #:id te delivery charge maf kora hoyeche. Notun mot: :total',
    'already_free' => 'Order #:id te delivery agei free. Mot: :total',
    'discount_applied' => '✅ Order #:id te :discount discount deya hoyeche. Notun mot: :total',
    'already_discount' => 'Order #:id te agei :discount discount ache. Mot: :total',
    'decline_free_threshold' => 'Sorry, free delivery :threshold ba tar beshi order e; apnar subtotal :subtotal, tai delivery charge maf kora jacche na.',
    'decline_free' => 'Sorry, :amount delivery charge maf korar sujog nei.',
    'decline_discount' => 'Sorry, :requested discount deya jacche na; sorbochcho :limit porjonto sombhob.',
    'ask_discount_amount' => 'Koto taka discount chacchen, bolun to?',
    'keep_or_cancel' => 'Order ta rakhben, naki cancel korben? Cancel korte chaile sposto kore confirm korun.',
    'cancel_ask' => 'Order #:id cancel korte chan? Nishchit hole "ha, confirm" likhun; na hole "na" likhun.',
    'cancelled' => 'Order #:id cancel kora hoyeche.',
    'kept' => 'Thik ache, order ta ager motoi thaklo.',
    'no_active_order' => 'Cancel korar moto kono active order nei.',
    'cancel_expired' => 'Cancel confirm korar somoy par hoye geche, order ta ager motoi ache. Cancel korte chaile abar bolun.',
    'invalid_phone' => 'Oi mobile number ta thik mone hocche na, tai bodlano hoyni. Ager number :phone-i ache; sothik 11-digit number din.',
    'modified' => '✅ Order #:id update kora hoyeche.',
    'already_set' => 'Order #:id te eta agei set kora ache. Mot: :total',
    'new_address' => 'Notun thikana: :address',
    'new_phone' => 'Notun number: :phone',
    'modify_stock' => 'Sorry, oi porimane stock nei, tai quantity bodlano jacche na.',
    'total' => 'Mot: :total',
    'ordering_paused' => 'Ager order ta pause ache, tai kichu place korini. Age deya details diye continue korte "order" bolun, ba catalog chan.',
    'handoff_ack' => 'Thik ache, dokaner ekjon manush ekhon theke reply diben. Ektu opekkha korun.',
    'human_ack' => 'Apnar message peyechi; dokaner ekjon manush reply diben.',
   ],
   'en' => [
    'waived' => '✅ Delivery charge waived on order #:id. New total: :total',
    'already_free' => 'Delivery is already free on order #:id. Total: :total',
    'discount_applied' => '✅ Discount :discount applied on order #:id. New total: :total',
    'already_discount' => 'Order #:id already has a :discount discount. Total: :total',
    'decline_free_threshold' => 'Sorry, free delivery applies to orders of :threshold or more; your subtotal is :subtotal, so the delivery charge cannot be waived.',
    'decline_free' => 'Sorry, the :amount delivery charge cannot be waived.',
    'decline_discount' => 'Sorry, a :requested discount is not possible; up to :limit is the most I can do.',
    'ask_discount_amount' => 'How much discount are you asking for?',
    'keep_or_cancel' => 'Would you like to keep the order, or cancel it? To cancel, please confirm explicitly.',
    'cancel_ask' => 'Do you want to cancel order #:id? Reply "yes, confirm" to cancel, or "no" to keep it.',
    'cancelled' => 'Order #:id has been cancelled.',
    'kept' => 'Okay, your order stays as it is.',
    'no_active_order' => 'There is no active order to cancel.',
    'cancel_expired' => 'That cancel confirmation expired, so your order is unchanged. Ask again if you still want to cancel.',
    'invalid_phone' => 'That mobile number does not look valid, so nothing was changed. The old number :phone stays; please give a correct 11-digit number.',
    'modified' => '✅ Order #:id updated.',
    'already_set' => 'That is already set on order #:id. Total: :total',
    'new_address' => 'New address: :address',
    'new_phone' => 'New phone: :phone',
    'modify_stock' => 'Sorry, that quantity is not in stock, so it cannot be changed.',
    'total' => 'Total: :total',
    'ordering_paused' => 'Your earlier order is paused, so I have not placed anything. Say "order" to continue with the details you already gave, or ask for the catalog.',
    'handoff_ack' => 'Okay, a person from the shop will reply from now on. Please wait a moment.',
    'human_ack' => 'Got your message; a person from the shop will reply.',
   ],
  ][$lang][$key];
  foreach ($vars as $k => $v) $s = str_replace(':'.$k, (string) $v, $s);
  return $s;
 }
}
