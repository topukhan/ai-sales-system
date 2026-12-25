<?php
namespace App\Ai;
use App\Models\Merchant;
use App\Models\Product;
// Deterministic, catalog-grounded: answers only from this merchant's
// active products, with merchant-declared availability. Never states a
// stock count (status-based has none; count-based count is not quoted).
class FakeProvider implements AiProvider {
 private function availabilityText(Product $p): string {
  return match ($p->availability_status) {
   'out_of_stock' => 'is out of stock',
   'low_stock' => 'is low stock',
   default => 'is available',
  };
 }
 public function reply(Merchant $merchant, string $message): string {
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
  return "I couldn't find that in this shop's catalog. Please ask about a listed product.";
 }
}
