<?php
namespace App\Ai;
use App\Models\Merchant;
use Illuminate\Support\Facades\Http;
use RuntimeException;
// Platform provider (AI_PROVIDER=gemini). Key resolution: merchant BYOK
// key first, platform env GEMINI_API_KEY as fallback.
// Grounded: catalog is the only source of product/price/availability
// facts. Conversation history is sent as multi-turn contents so the
// model remembers what the customer already gave and never re-asks.
// extractOrder returns structured fields only; the backend validates
// and authorizes — the model never sets prices or creates orders.
class GeminiProvider implements AiProvider, OrderExtractor {
 private function key(Merchant $merchant): string {
  $key = $merchant->gemini_api_key ?: config('ai.gemini.key');
  if (!$key) throw new RuntimeException('Gemini API key not configured');
  return $key;
 }
 private function generate(Merchant $merchant, string $system,
  array $contents, bool $json = false): string {
  $payload = ['systemInstruction' => ['parts' => [['text' => $system]]],
   'contents' => $contents];
  if ($json) {
   $payload['generationConfig'] = ['responseMimeType' => 'application/json',
    'temperature' => 0];
  }
  $model = config('ai.gemini.model');
  $res = Http::timeout(20)->withHeaders(['x-goog-api-key' => $this->key($merchant)])
   ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
    $payload);
  $res->throw();
  $text = data_get($res->json(), 'candidates.0.content.parts.0.text');
  if (!$text) throw new RuntimeException('Empty AI response');
  return $text;
 }
 private function contents(array $history, ?string $message = null): array {
  $contents = [];
  foreach ($history as $turn) {
   $body = trim((string) ($turn['body'] ?? ''));
   if ($body === '') continue;
   $role = ($turn['role'] ?? 'user') === 'model' ? 'model' : 'user';
   // Gemini requires alternating roles; merge consecutive same-role turns.
   $last = count($contents) - 1;
   if ($last >= 0 && $contents[$last]['role'] === $role) {
    $contents[$last]['parts'][0]['text'] .= "\n".$body;
   } else {
    $contents[] = ['role' => $role, 'parts' => [['text' => $body]]];
   }
  }
  if ($message !== null
   && (empty($contents) || end($contents)['parts'][0]['text'] !== $message)) {
   $contents[] = ['role' => 'user', 'parts' => [['text' => $message]]];
  }
  if (empty($contents)) {
   $contents[] = ['role' => 'user', 'parts' => [['text' => (string) $message]]];
  }
  // First turn must be user.
  if ($contents[0]['role'] !== 'user') array_shift($contents);
  return $contents;
 }
 public function reply(Merchant $merchant, string $message, array $history = [], array $state = []): string {
  $catalog = $merchant->products()
   ->get(['name','price','description','availability_status','is_active'])->toJson();
  $system = "You are a shop assistant. Answer ONLY from this catalog JSON, "
   ."never invent products, prices, availability or stock counts. "
   ."Availability is exactly each product's availability_status (in_stock, "
   ."low_stock or out_of_stock); never state a stock count number. Do not "
   ."offer products with is_active false, and say out_of_stock products "
   ."cannot be ordered now. If not in catalog, say so. "
   ."The conversation history is real: remember everything the customer "
   ."already told you (product, name, phone, address) and NEVER ask again "
   ."for information already given. Reply in the customer's language "
   ."(Bangla, Banglish or English). Catalog: {$catalog} "
   ."STATE (authoritative, from the database; it outranks the history "
   ."and your own guesses): ".json_encode($state)." Rules: known_slots "
   ."are already known, never re-ask them. If active_order exists, it "
   ."is the customer's real order: quote its totals exactly, never "
   ."invent a new order, discount, waive or cancellation; pricing "
   ."policy is the only discount/delivery authority and the backend "
   ."applies any change, not you. If pending_action exists, the "
   ."customer must explicitly confirm it before anything happens.";
  return $this->generate($merchant, $system, $this->contents($history, $message));
 }
 public function extractOrder(Merchant $merchant, array $history): ?array {
  $catalog = $merchant->products()->where('is_active', true)
   ->get(['id','name','availability_status'])->toJson();
  $system = "Extract order fields from the customer conversation. "
   ."Reply with JSON only, exactly: {\"intent\":bool,\"product_id\":int|null,"
   ."\"quantity\":int,\"customer_name\":string|null,\"phone\":string|null,"
   ."\"address\":string|null,\"intent_type\":\"order|negotiate|cancel|modify|"
   ."handoff|confirm|question\",\"conditional_cancel\":bool,"
   ."\"negotiate_kind\":\"free_delivery|discount|null\","
   ."\"requested_discount\":number|null,\"modify_address\":string|null,"
   ."\"modify_phone\":string|null,\"modify_quantity\":int|null,"
   ."\"response\":\"yes|no|null\"}. intent is true only if the customer wants "
   ."to order/buy (any language: Bangla, Banglish, English) or has given "
   ."product + name + phone + address. intent_type describes the LATEST "
   ."customer turn: negotiate = asks free delivery/discount, cancel = "
   ."wants the order cancelled, conditional_cancel = cancel only if a "
   ."demand is refused (e.g. free delivery na dile cancel), modify = "
   ."change address/phone/quantity (put new values in modify_*), "
   ."handoff = wants a human/merchant, confirm = yes/no answer. "
   ."product_id must be an id from this catalog or null; never invent "
   ."ids, prices or totals. Use slot values from ANY customer turn, "
   ."latest correction wins. Catalog: {$catalog}";
  $text = $this->generate($merchant, $system, $this->contents($history), true);
  $data = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $text)), true);
  if (!is_array($data)) return null;
  $type = in_array($data['intent_type'] ?? null,
   ['order','negotiate','cancel','modify','handoff','confirm','question'], true)
   ? $data['intent_type'] : (!empty($data['intent']) ? 'order' : 'question');
  if (empty($data['intent']) && $type === 'question') return null;
  // AI extraction is history-wide; it cannot by itself prove explicit
  // current-turn order intent. Deterministic current-turn detection in
  // the webhook merge is authoritative for capture gating.
  return ['intent' => !empty($data['intent']) || $type === 'order',
   'current_order_intent' => false,
   'product_id' => isset($data['product_id']) ? (int) $data['product_id'] : null,
   'quantity' => max(1, min(100, (int) ($data['quantity'] ?? 1))),
   'customer_name' => $data['customer_name'] ?? null,
   'phone' => $data['phone'] ?? null,
   'address' => $data['address'] ?? null,
   'intent_type' => $type,
   'conditional_cancel' => !empty($data['conditional_cancel']),
   'negotiate_kind' => in_array($data['negotiate_kind'] ?? null,
    ['free_delivery','discount'], true) ? $data['negotiate_kind'] : null,
   'requested_discount' => isset($data['requested_discount'])
    && is_numeric($data['requested_discount'])
    ? number_format((float) $data['requested_discount'], 2, '.', '') : null,
   'modify_address' => $data['modify_address'] ?? null,
   'modify_phone' => $data['modify_phone'] ?? null,
   'modify_quantity' => isset($data['modify_quantity'])
    ? max(1, min(100, (int) $data['modify_quantity'])) : null,
   'response' => in_array($data['response'] ?? null, ['yes','no'], true)
    ? $data['response'] : null];
 }
}
