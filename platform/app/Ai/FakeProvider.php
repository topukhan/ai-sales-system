<?php
namespace App\Ai;
use App\Models\Merchant;
// Deterministic, catalog-grounded: answers only from this merchant's products.
class FakeProvider implements AiProvider {
 public function reply(Merchant $merchant, string $message): string {
  $products = $merchant->products()->orderBy('name')->get();
  foreach ($products as $p) {
   if (stripos($message,$p->name) !== false) {
    return "{$p->name} is available. Price: {$p->price}.";
   }
  }
  if (preg_match('/\b(products?|catalog|list|available)\b/i',$message) && $products->isNotEmpty()) {
   return 'Available products: '.$products->map(fn ($p)=>"{$p->name} ({$p->price})")->implode(', ').'.';
  }
  return "I couldn't find that in this shop's catalog. Please ask about a listed product.";
 }
}
