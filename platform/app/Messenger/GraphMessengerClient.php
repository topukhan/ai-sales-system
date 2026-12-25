<?php
namespace App\Messenger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
class GraphMessengerClient implements MessengerClient {
 private function url(string $pageId, string $suffix = ''): string {
  return rtrim((string) config('messenger.graph_base_url'), '/').'/'
   .trim((string) config('messenger.graph_version'), '/').'/'
   .rawurlencode($pageId).$suffix;
 }
 public function sendText(string $pageId, string $psid, string $text,
  ?string $pageToken = null): array {
  $token = (string) ($pageToken ?: config('messenger.page_access_token'));
  if ($token === '') throw new RuntimeException('Messenger page token is not configured.');
  $response = Http::withToken($token)->acceptJson()->timeout(10)
   ->post($this->url($pageId, '/messages'), [
   'messaging_type' => 'RESPONSE',
   'recipient' => ['id' => $psid],
   'message' => ['text' => $text],
  ]);
  if (!$response->successful()) {
   // Never include Graph body/token in exceptions, logs, or audit metadata.
   throw new RuntimeException('Messenger send failed with HTTP '.$response->status().'.');
  }
  return ['message_id' => $response->json('message_id')];
 }
 public function validatePageToken(string $pageId, string $token): array {
  $fail = fn (string $error) => ['ok' => false, 'page_id' => null,
   'name' => null, 'error' => $error];
  if ($token === '') return $fail('invalid');
  try {
   $response = Http::withToken($token)->acceptJson()->timeout(10)
    ->get($this->url($pageId), ['fields' => 'id,name']);
  } catch (ConnectionException) {
   return $fail('unavailable');
  }
  if ($response->serverError()) return $fail('unavailable');
  if (!$response->successful()) return $fail('invalid');
  $id = (string) ($response->json('id') ?? '');
  if ($id === '') return $fail('invalid');
  if ($id !== $pageId) return $fail('mismatch');
  return ['ok' => true, 'page_id' => $id,
   'name' => $response->json('name'), 'error' => null];
 }
}
