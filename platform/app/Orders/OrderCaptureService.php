<?php
namespace App\Orders;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Merchant;
use App\Conversation\ConversationState;
use App\Models\Product;
use Illuminate\Validation\ValidationException;
/**
 * Channel-agnostic order capture from a conversation. Extraction (AI or
 * deterministic) only proposes fields; this service validates them and
 * authorizes creation through OrderService (availability + pricing).
 * Returns a customer reply when order intent is present, null when the
 * conversation is not about ordering (caller falls through to AI reply).
 * Asks only for fields still missing — never re-asks what was given.
 */
class OrderCaptureService {
 public function __construct(private OrderService $orders) {}
 public function handle(Merchant $merchant, Conversation $conversation,
  array $history, ?array $extraction): ?string {
  if (!$extraction || empty($extraction['intent'])) return null;
  // Capture gate: only an explicit order/confirm turn (or a slot turn
  // inside an already-started collection, flagged by
  // SalesConversationService::prepareExtraction) may create an order.
  // Question/negotiate/cancel/modify/handoff turns never capture, even
  // when remembered slots are complete.
  $type = $extraction['intent_type'] ?? 'order';
  if (!in_array($type, ['order', 'confirm'], true)) return null;
  if (array_key_exists('capture_allowed', $extraction)
   && !$extraction['capture_allowed']) return null;
  // INVARIANT: slot prompts exist only in ORDERING mode. Browsing,
  // confirming and handoff turns must never ask for order slots,
  // whatever history/extraction says.
  if (ConversationState::mode($conversation) !== 'ORDERING') return null;
  $lang = $this->language($history);
  $product = !empty($extraction['product_id'])
   ? Product::where('tenant_id', $merchant->id)->find($extraction['product_id'])
   : null;
  $name = trim((string) ($extraction['customer_name'] ?? ''));
  $phone = DeterministicOrderExtractor::normalizePhone($extraction['phone'] ?? null);
  $address = trim((string) ($extraction['address'] ?? ''));
  $quantity = max(1, min(100, (int) ($extraction['quantity'] ?? 1)));
  $missing = [];
  if (!$product) $missing[] = 'product';
  if (mb_strlen($name) < 2) $missing[] = 'name';
  if (!$phone) $missing[] = 'phone';
  if (mb_strlen($address) < 10) $missing[] = 'address';
  if ($missing) return $this->askMissing($lang, $missing, $merchant, $history);
  if (!$product->is_active || !$product->isOrderable($quantity)) {
   return $this->t($lang, 'out_of_stock', ['product' => $product->name]);
  }
  $payment = $merchant->cod_enabled ? 'cod' : null;
  // Same conversation + product + qty + phone + address = same order,
  // however many times the customer repeats/confirms it.
  $key = 'capture:'.sha1(implode('|', [$conversation->id, $product->id,
   $quantity, $phone, mb_strtolower(preg_replace('/\s+/', ' ', $address))]));
  try {
   [$order, $duplicate] = $this->orders->create($merchant, $conversation,
    [['product_id' => $product->id, 'quantity' => $quantity]], $key,
    null, $payment, $name, $phone, $address, true);
   if ($duplicate && $order->status === 'cancelled') {
    // A cancelled order must not block a genuine re-order.
    [$order, $duplicate] = $this->orders->create($merchant, $conversation,
     [['product_id' => $product->id, 'quantity' => $quantity]],
     $key.':r'.$order->id, null, $payment, $name, $phone, $address, true);
   }
  } catch (ValidationException $e) {
   $msg = collect($e->errors())->flatten()->first() ?? '';
   if (str_contains($msg, 'out of stock')) {
    return $this->t($lang, 'out_of_stock', ['product' => $product->name]);
   }
   throw $e;
  }
  $slots = $conversation->context_slots ?? [];
  $slots['_order_collecting'] = false;
  $slots['_mode'] = 'BROWSING';
  $slots['_catalog_active'] = false;
  unset($slots['_slots_boundary_message_id']);
  $conversation->update(['context_slots' => $slots]);
  $conversation->context_slots = $slots;
  AuditLog::record($merchant->id,
   $duplicate ? 'order.capture_duplicate' : 'order.captured', $order,
   ['channel' => $conversation->channel, 'total' => (string) $order->grand_total]);
  $lines = [$this->t($lang, $duplicate ? 'already' : 'placed',
    ['id' => $order->id])];
  foreach ($order->items as $i) {
   $lines[] = "{$i->name} × {$i->quantity} — {$i->line_total}";
  }
  $lines[] = $this->t($lang, 'delivery', ['amount' => (string) $order->delivery_charge]);
  if (bccomp((string) $order->cod_fee, '0', 2) > 0) {
   $lines[] = $this->t($lang, 'cod_fee', ['amount' => (string) $order->cod_fee]);
  }
  $lines[] = $this->t($lang, $payment === 'cod' ? 'cod_total' : 'total',
   ['amount' => (string) $order->due_amount]);
  $lines[] = "{$name}, {$phone}\n{$address}";
  return implode("\n", $lines);
 }
 private function language(array $history): string {
  $text = implode("\n", array_map(fn ($t) => (string) ($t['body'] ?? ''),
   array_filter($history, fn ($t) => ($t['role'] ?? '') === 'user')));
  if (preg_match('/\p{Bengali}/u', $text)) return 'bn';
  if (preg_match('/\b(ami|nam|thikana|kinbo|nite|chai|ache|koto|diben|pathan)\b/i', $text)) {
   return 'banglish';
  }
  return 'en';
 }
 private function askMissing(string $lang, array $missing, Merchant $merchant, array $history = []): string {
  $labels = [
   'bn' => ['product' => 'কোন product নিতে চান', 'name' => 'আপনার নাম',
    'phone' => 'মোবাইল নম্বর', 'address' => 'ডেলিভারির ঠিকানা'],
   'banglish' => ['product' => 'kon product niben', 'name' => 'apnar nam',
    'phone' => 'mobile number', 'address' => 'delivery address'],
   'en' => ['product' => 'which product you want', 'name' => 'your name',
    'phone' => 'your mobile number', 'address' => 'your delivery address'],
  ][$lang];
  $ask = implode(', ', array_map(fn ($f) => $labels[$f], $missing));
  $text = $this->t($lang, 'ask', ['fields' => $ask]);
  if (in_array('product', $missing, true)) {
   // Relevant matches only, never dump the whole catalog: products
   // whose name shares a word with the customer's latest message.
   $latest = mb_strtolower((string) (collect($history)
    ->where('role', 'user')->last()['body'] ?? ''));
   $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $latest),
    fn ($w) => mb_strlen($w) >= 3);
   $matches = $merchant->products()->where('is_active', true)
    ->where('availability_status', '!=', 'out_of_stock')
    ->orderBy('name')->get()
    ->filter(fn ($p) => collect($words)->contains(
     fn ($w) => mb_stripos($p->name, $w) !== false))
    ->take(5);
   if ($matches->isNotEmpty()) {
    $text .= "\n".$matches->values()->map(fn ($p, $i) =>
     ($i + 1).'. '.$p->name.' — '.number_format((float) $p->price, 2))
     ->implode("\n");
   } else {
    $text .= "\n".['bn' => 'কোন ধরনের পণ্য চান? নামটা লিখুন, খুঁজে দিচ্ছি।',
     'banglish' => 'Kon dhoroner product chan? Nam ta likhun, khuje dicchi.',
     'en' => 'What type of product do you want? Type its name and I will find it.'][$lang];
   }
  }
  return $text;
 }
 private function t(string $lang, string $key, array $vars = []): string {
  $s = [
   'bn' => [
    'ask' => 'অর্ডারের জন্য শুধু এটা দরকার: :fields।',
    'available' => 'Available: :names',
    'out_of_stock' => 'দুঃখিত, :product এখন out of stock, অর্ডার করা যাচ্ছে না।',
    'placed' => '✅ অর্ডার confirm হয়েছে (#:id)।',
    'already' => 'আপনার অর্ডার আগেই নেওয়া হয়েছে (#:id), নতুন করে আর তৈরি হয়নি।',
    'delivery' => 'ডেলিভারি চার্জ: :amount',
    'cod_fee' => 'COD ফি: :amount',
    'cod_total' => 'ডেলিভারির সময় পরিশোধ (COD): :amount',
    'total' => 'মোট: :amount',
   ],
   'banglish' => [
    'ask' => 'Order er jonno shudhu eta lagbe: :fields.',
    'available' => 'Available: :names',
    'out_of_stock' => 'Sorry, :product ekhon out of stock, order kora jacche na.',
    'placed' => '✅ Order confirm hoyeche (#:id).',
    'already' => 'Apnar order agei newa hoyeche (#:id), notun kore ar toiri hoyni.',
    'delivery' => 'Delivery charge: :amount',
    'cod_fee' => 'COD fee: :amount',
    'cod_total' => 'Deliveryr somoy porishodh (COD): :amount',
    'total' => 'Mot: :amount',
   ],
   'en' => [
    'ask' => 'To place the order I just need: :fields.',
    'available' => 'Available: :names',
    'out_of_stock' => 'Sorry, :product is out of stock and cannot be ordered now.',
    'placed' => '✅ Order confirmed (#:id).',
    'already' => 'Your order was already placed (#:id); no duplicate was created.',
    'delivery' => 'Delivery charge: :amount',
    'cod_fee' => 'COD fee: :amount',
    'cod_total' => 'Pay on delivery (COD): :amount',
    'total' => 'Total: :amount',
   ],
  ][$lang][$key];
  foreach ($vars as $k => $v) $s = str_replace(':'.$k, (string) $v, $s);
  return $s;
 }
}
