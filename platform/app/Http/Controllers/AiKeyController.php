<?php
namespace App\Http\Controllers;
use App\Models\AuditLog;
use App\Models\Merchant;
use Illuminate\Http\Request;
// Merchant BYOK Gemini key: write-only, encrypted at rest, status only.
// Absent key = platform env fallback is used.
class AiKeyController extends Controller {
 private function merchant(Request $r): Merchant {
  $m = $r->user()->currentMerchant();
  abort_if(!$m, 403);
  return $m;
 }
 private function payload(Merchant $m): array {
  return ['has_key' => $m->hasGeminiKey(),
   'key_updated_at' => $m->gemini_key_updated_at?->toIso8601String(),
   'platform_fallback' => !empty(config('ai.gemini.key'))];
 }
 public function show(Request $r) { return $this->payload($this->merchant($r)); }
 public function update(Request $r) {
  $m = $this->merchant($r);
  $data = $r->validate(['gemini_api_key' => 'required|string|min:20|max:256']);
  $m->gemini_api_key = trim($data['gemini_api_key']);
  $m->gemini_key_updated_at = now();
  $m->save();
  AuditLog::record($m->id, 'ai.key_rotated', $m, ['user_id' => $r->user()->id]);
  return $this->payload($m->fresh());
 }
 public function destroy(Request $r) {
  $m = $this->merchant($r);
  $m->gemini_api_key = null;
  $m->gemini_key_updated_at = null;
  $m->save();
  AuditLog::record($m->id, 'ai.key_removed', $m, ['user_id' => $r->user()->id]);
  return $this->payload($m->fresh());
 }
}
