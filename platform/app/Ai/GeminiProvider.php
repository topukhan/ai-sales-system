<?php
namespace App\Ai;
use App\Models\Merchant;
use Illuminate\Support\Facades\Http;
use RuntimeException;
// Platform provider (AI_PROVIDER=gemini). Key resolution: merchant BYOK
// key first, platform env GEMINI_API_KEY as fallback.
// Grounded: catalog is the only source of product/price/availability
// facts in the prompt. Availability comes from availability_status/is_active
// only; the model is told never to invent availability or a stock count.
class GeminiProvider implements AiProvider {
 public function reply(Merchant $merchant, string $message): string {
  $key = $merchant->gemini_api_key ?: config('ai.gemini.key');
  if (!$key) throw new RuntimeException('Gemini API key not configured');
  $catalog = $merchant->products()
   ->get(['name','price','availability_status','is_active'])->toJson();
  $prompt = "You are a shop assistant. Answer ONLY from this catalog JSON, never invent products, prices, availability or stock counts. Availability is exactly each product's availability_status (in_stock, low_stock or out_of_stock); never state a stock count number. Do not offer products with is_active false, and say out_of_stock products cannot be ordered now. If not in catalog, say so. Catalog: {$catalog}\nCustomer: {$message}";
  $model = config('ai.gemini.model');
  $res = Http::timeout(20)->withHeaders(['x-goog-api-key'=>$key])->post(
   "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
   ['contents'=>[['parts'=>[['text'=>$prompt]]]]]);
  $res->throw();
  $text = data_get($res->json(),'candidates.0.content.parts.0.text');
  if (!$text) throw new RuntimeException('Empty AI response');
  return $text;
 }
}
