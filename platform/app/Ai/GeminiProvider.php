<?php
namespace App\Ai;
use App\Models\Merchant;
use Illuminate\Support\Facades\Http;
use RuntimeException;
// Real provider behind env config (AI_PROVIDER=gemini, GEMINI_API_KEY).
// Grounded: catalog is the only source of product/price facts in the prompt.
class GeminiProvider implements AiProvider {
 public function reply(Merchant $merchant, string $message): string {
  $key = config('ai.gemini.key');
  if (!$key) throw new RuntimeException('GEMINI_API_KEY not configured');
  $catalog = $merchant->products()->get(['name','price'])->toJson();
  $prompt = "You are a shop assistant. Answer ONLY from this catalog JSON, never invent products, prices or stock. If not in catalog, say so. Catalog: {$catalog}\nCustomer: {$message}";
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
