<?php
namespace App\Messenger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
class GraphMessengerClient implements MessengerClient {
 private function url(string $pageId, string $suffix = ''): string {
  return rtrim((string) config('messenger.graph_base_url'), '/').'/'
   .trim((string) config('messenger.graph_version'), '/').'/'
   .rawurlencode($pageId).$suffix;
 }
 // appsecret_proof: HMAC-SHA256 of token keyed with app secret. Required
 // when the Meta app enables "Require App Secret"; harmless otherwise.
 // Only when platform app secret is configured (env). Never logged.
 private function proof(string $token): array {
  $secret = (string) config('messenger.app_secret');
  return $secret === '' ? []
   : ['appsecret_proof' => hash_hmac('sha256', $token, $secret)];
 }
 // Safe diagnostics ONLY: HTTP status + numeric code/subcode + type.
 // Never token, error message, or response body (may echo secrets).
 private function logFailure(Response $r, string $context): void {
  $e = $r->json('error');
  Log::warning('messenger.graph_failure', [
   'context' => $context,
   'http_status' => $r->status(),
   'error_code' => is_array($e) && is_numeric($e['code'] ?? null)
    ? (int) $e['code'] : null,
   'error_subcode' => is_array($e) && is_numeric($e['error_subcode'] ?? null)
    ? (int) $e['error_subcode'] : null,
   'error_type' => is_array($e) && is_string($e['type'] ?? null)
    ? substr(preg_replace('/[^A-Za-z0-9_]/', '', $e['type']), 0, 64) : null,
   'graph_version' => (string) config('messenger.graph_version'),
  ]);
 }
 public function sendText(string $pageId, string $psid, string $text,
  ?string $pageToken = null, array $quickReplies = []): array {
  $token = (string) ($pageToken ?: config('messenger.page_access_token'));
  if ($token === '') throw new RuntimeException('Messenger page token is not configured.');
  $response = Http::withToken($token)->acceptJson()->timeout(10)
   ->post($this->url($pageId, '/messages'), $this->proof($token) + [
   'messaging_type' => 'RESPONSE',
   'recipient' => ['id' => $psid],
   'message' => ['text' => $text] + ($quickReplies ? ['quick_replies' =>
    array_map(fn ($o) => ['content_type' => 'text',
     'title' => is_array($o) ? $o['title'] : $o,
     'payload' => is_array($o) ? $o['payload']
      : 'catalog:'.strtolower(str_replace(' ', '_', (string) $o))],
     array_slice($quickReplies, 0, 13))] : []),
  ]);
  if (!$response->successful()) {
   $this->logFailure($response, 'send');
   // Never include Graph body/token in exceptions, logs, or audit metadata.
   throw new RuntimeException('Messenger send failed with HTTP '.$response->status().'.');
  }
  return ['message_id' => $response->json('message_id')];
 }
 public function validatePageToken(string $pageId, string $token): array {
  if ($token === '') return $this->fail('invalid');
  // Proper validation when platform app credentials are configured:
  // debug_token tells us validity, token type, owning page and scopes
  // without needing pages_read_engagement on the merchant token.
  // Without them, fall back to GET /me?fields=id with the token itself.
  $appId = trim((string) config('messenger.app_id'));
  $appSecret = (string) config('messenger.app_secret');
  return ($appId !== '' && $appSecret !== '')
   ? $this->validateViaDebugToken($pageId, $token, $appId, $appSecret)
   : $this->validateViaMe($pageId, $token);
 }
 private function fail(string $error): array {
  return ['ok' => false, 'page_id' => null, 'name' => null,
   'error' => $error];
 }
 // GET /debug_token?input_token=TOKEN&access_token=APP_ID|APP_SECRET
 // The app access token is platform env only; neither it nor the merchant
 // token is ever logged or returned. HTTP failure here means our app
 // credentials/Graph are at fault, not the merchant token: unavailable.
 private function validateViaDebugToken(string $pageId, string $token,
  string $appId, string $appSecret): array {
  try {
   $response = Http::acceptJson()->timeout(10)
    ->get($this->url('debug_token'), [
     'input_token' => $token,
     'access_token' => $appId.'|'.$appSecret,
    ]);
  } catch (ConnectionException) {
   return $this->fail('unavailable');
  }
  if (!$response->successful()) {
   $this->logFailure($response, 'validate_debug_token');
   return $this->fail('unavailable');
  }
  $data = $response->json('data');
  if (!is_array($data)) return $this->fail('unavailable');
  if (($data['is_valid'] ?? false) !== true) return $this->fail('invalid');
  if (($data['type'] ?? null) !== 'PAGE') return $this->fail('not_page');
  if (isset($data['app_id']) && (string) $data['app_id'] !== $appId) {
   return $this->fail('wrong_app');
  }
  $profileId = (string) ($data['profile_id'] ?? '');
  if ($profileId === '' || $profileId !== $pageId) {
   return $this->fail('mismatch');
  }
  $scopes = $data['scopes'] ?? null;
  if (!is_array($scopes) || !in_array('pages_messaging', $scopes, true)) {
   return $this->fail('missing_scope');
  }
  return ['ok' => true, 'page_id' => $profileId,
   'name' => null, 'error' => null];
 }
 private function validateViaMe(string $pageId, string $token): array {
  $fail = fn (string $error) => $this->fail($error);
  try {
   // GET /me with a page token returns the page itself. GET /{page_id}
   // needs pages_read_engagement and rejects valid Messenger page tokens.
   // fields=id only: Graph v25 rejects name for a page token with error
   // 100 (invalid parameter), which looked like an invalid token.
   $response = Http::withToken($token)->acceptJson()->timeout(10)
    ->get($this->url('me'), ['fields' => 'id'] + $this->proof($token));
  } catch (ConnectionException) {
   return $fail('unavailable');
  }
  if (!$response->successful()) {
   $this->logFailure($response, 'validate_page_token');
   return $fail($response->serverError() ? 'unavailable' : 'invalid');
  }
  $id = (string) ($response->json('id') ?? '');
  if ($id === '') return $fail('invalid');
  if ($id !== $pageId) return $fail('mismatch');
  return ['ok' => true, 'page_id' => $id,
   'name' => $response->json('name'), 'error' => null];
 }
}
