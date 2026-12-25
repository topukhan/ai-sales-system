<?php
namespace App\Http\Controllers;
use App\Models\AuditLog;
use App\Models\Merchant;
use App\Models\MessengerPage;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
// Dashboard config: page_id + active only. App secret and page access token
// are server env, never accepted from or returned to the dashboard.
class MessengerPageController extends Controller {
 private function merchant(Request $r): Merchant {
  $m = $r->user()->currentMerchant();
  abort_if(!$m, 403);
  return $m;
 }
 private function payload(MessengerPage $p): array {
  return ['id' => $p->id, 'page_id' => $p->page_id,
   'is_active' => (bool) $p->is_active];
 }
 public function index(Request $r) {
  return MessengerPage::forMerchant($this->merchant($r))->orderBy('id')->get()
   ->map(fn ($p) => $this->payload($p));
 }
 public function store(Request $r) {
  $m = $this->merchant($r);
  $data = $r->validate([
   'page_id' => ['required', 'string', 'max:64', 'regex:/^[0-9]+$/',
    Rule::unique('messenger_pages', 'page_id')],
   'is_active' => 'nullable|boolean',
  ]);
  $p = new MessengerPage($data);
  $p->tenant_id = $m->id;
  $p->is_active = $data['is_active'] ?? true;
  $p->save();
  AuditLog::record($m->id, 'messenger.page_connected', $p,
   ['user_id' => $r->user()->id, 'page_id' => $p->page_id]);
  return response()->json($this->payload($p), 201);
 }
 public function update(Request $r, int $page) {
  $m = $this->merchant($r);
  $p = MessengerPage::forMerchant($m)->findOrFail($page);
  $data = $r->validate([
   'page_id' => ['sometimes', 'string', 'max:64', 'regex:/^[0-9]+$/',
    Rule::unique('messenger_pages', 'page_id')->ignore($p->id)],
   'is_active' => 'sometimes|boolean',
  ]);
  $p->update($data);
  AuditLog::record($m->id, 'messenger.page_updated', $p,
   ['user_id' => $r->user()->id, 'page_id' => $p->page_id,
    'is_active' => (bool) $p->is_active]);
  return $this->payload($p->fresh());
 }
 public function destroy(Request $r, int $page) {
  $m = $this->merchant($r);
  $p = MessengerPage::forMerchant($m)->findOrFail($page);
  $pageId = $p->page_id;
  $p->delete();
  AuditLog::record($m->id, 'messenger.page_disconnected', null,
   ['user_id' => $r->user()->id, 'page_id' => $pageId]);
  return response()->noContent();
 }
}
