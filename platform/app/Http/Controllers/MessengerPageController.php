<?php
namespace App\Http\Controllers;
use App\Models\AuditLog;
use App\Models\Merchant;
use App\Models\MessengerPage;
use App\Messenger\MessengerClient;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
// Dashboard config: page_id + active + write-only page access token.
// The token is stored encrypted, never returned (status only). The Meta
// app secret stays platform env and is never accepted here.
class MessengerPageController extends Controller {
 public function __construct(private MessengerClient $client) {}
 // Token is saved only after Graph confirms it belongs to this page_id.
 // A green "Token saved" therefore means verified, not just stored.
 private function assertTokenMatchesPage(string $pageId, string $token): void {
  $result = $this->client->validatePageToken($pageId, $token);
  if ($result['ok']) return;
  $message = match ($result['error']) {
   'mismatch' => 'This token belongs to a different Facebook Page than '
    .'Page ID '.$pageId.'. Check the Page ID and paste that page\'s token.',
   'unavailable' => 'Could not verify the token with Facebook right now. '
    .'Nothing was saved; please try again.',
   default => 'Facebook rejected this token for Page ID '.$pageId.'. '
    .'Paste a valid Page access token for that page.',
  };
  throw ValidationException::withMessages(['page_access_token' => $message]);
 }
 private function merchant(Request $r): Merchant {
  $m = $r->user()->currentMerchant();
  abort_if(!$m, 403);
  return $m;
 }
 private function payload(MessengerPage $p): array {
  return ['id' => $p->id, 'page_id' => $p->page_id,
   'is_active' => (bool) $p->is_active,
   'has_token' => $p->hasToken(),
   'token_updated_at' => $p->token_updated_at?->toIso8601String()];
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
   'page_access_token' => 'nullable|string|min:20|max:512',
  ]);
  $p = new MessengerPage(['page_id' => $data['page_id']]);
  $p->tenant_id = $m->id;
  $p->is_active = $data['is_active'] ?? true;
  if (!empty($data['page_access_token'])) {
   $this->assertTokenMatchesPage($data['page_id'],
    trim($data['page_access_token']));
   $p->page_access_token = trim($data['page_access_token']);
   $p->token_updated_at = now();
  }
  $p->save();
  AuditLog::record($m->id, 'messenger.page_connected', $p,
   ['user_id' => $r->user()->id, 'page_id' => $p->page_id,
    'has_token' => $p->hasToken()]);
  return response()->json($this->payload($p), 201);
 }
 public function update(Request $r, int $page) {
  $m = $this->merchant($r);
  $p = MessengerPage::forMerchant($m)->findOrFail($page);
  $data = $r->validate([
   'page_id' => ['sometimes', 'string', 'max:64', 'regex:/^[0-9]+$/',
    Rule::unique('messenger_pages', 'page_id')->ignore($p->id)],
   'is_active' => 'sometimes|boolean',
   // Write-only: a string rotates, explicit null/'' removes, absent keeps.
   'page_access_token' => 'sometimes|nullable|string|min:20|max:512',
  ]);
  $tokenAction = null;
  $effectivePageId = $data['page_id'] ?? $p->page_id;
  if (array_key_exists('page_access_token', $data)) {
   $token = trim((string) ($data['page_access_token'] ?? ''));
   if ($token !== '') {
    $this->assertTokenMatchesPage($effectivePageId, $token);
   }
   $p->page_access_token = $token === '' ? null : $token;
   $p->token_updated_at = $token === '' ? null : now();
   $tokenAction = $token === '' ? 'removed' : 'rotated';
   unset($data['page_access_token']);
  } elseif ($effectivePageId !== $p->page_id && $p->hasToken()) {
   // Page ID changed but token kept: it must still belong to the new page.
   $this->assertTokenMatchesPage($effectivePageId, (string) $p->page_access_token);
  }
  $p->fill($data)->save();
  AuditLog::record($m->id, 'messenger.page_updated', $p,
   ['user_id' => $r->user()->id, 'page_id' => $p->page_id,
    'is_active' => (bool) $p->is_active, 'token' => $tokenAction]);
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
