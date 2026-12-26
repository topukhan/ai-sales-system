<?php
namespace App\Ai;
use App\Models\Merchant;
use App\Models\Product;
use App\Orders\DeterministicOrderExtractor;
// Deterministic, catalog-grounded: answers only from this merchant's
// active products, with merchant-declared availability. Never states a
// stock count (status-based has none; count-based count is not quoted).
// History-aware: a product mentioned earlier in the conversation is
// remembered, so follow-ups ("dam koto?") resolve to it.
class FakeProvider implements AiProvider, OrderExtractor {
 private function availabilityText(Product $p): string {
  return match ($p->availability_status) {
   'out_of_stock' => 'is out of stock',
   'low_stock' => 'is low stock',
   default => 'is available',
  };
 }
 public function reply(Merchant $merchant, string $message, array $history = [], array $state = []): string {
  $products = $merchant->products()->where('is_active',true)->orderBy('name')->get();
  foreach ($products as $p) {
   if (stripos($message,$p->name) !== false) {
    return "{$p->name} {$this->availabilityText($p)}. Price: {$p->price}.";
   }
  }
  if (preg_match('/\b(products?|catalog|list|available)\b/i',$message) && $products->isNotEmpty()) {
   return 'Available products: '.$products->map(function ($p) {
    $suffix = $p->availability_status === 'in_stock' ? ''
     : ', '.str_replace('_',' ',$p->availability_status);
    return "{$p->name} ({$p->price}{$suffix})";
   })->implode(', ').'.';
  }
  // Follow-up about a product mentioned earlier: answer from history
  // instead of pretending the conversation started now.
  // Only genuine follow-ups resolve from history; a new product
  // question ("Do you have a spaceship?") must not.
  if (!preg_match('/dam|price|koto|ache|available|stock|order|kinbo|nibo|দাম|আছে|কত/iu', $message)) {
   return "I couldn't find that in this shop's catalog. Please ask about a listed product.";
  }
  $userTurns = array_filter($history, fn ($t) => ($t['role'] ?? '') === 'user');
  foreach (array_reverse($userTurns) as $turn) {
   foreach ($products as $p) {
    if (stripos((string) $turn['body'],$p->name) !== false) {
     return "{$p->name} {$this->availabilityText($p)}. Price: {$p->price}.";
    }
   }
  }
  return "I couldn't find that in this shop's catalog. Please ask about a listed product.";
 }
 public function extractOrder(Merchant $merchant, array $history): ?array {
  $x = (new DeterministicOrderExtractor)->extract($merchant, $history);
  return ($x['intent'] || $x['intent_type'] !== 'question') ? $x : null;
 }
}
