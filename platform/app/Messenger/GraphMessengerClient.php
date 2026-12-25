<?php
namespace App\Messenger;
use Illuminate\Support\Facades\Http;
use RuntimeException;
class GraphMessengerClient implements MessengerClient {
 public function sendText(string $pageId, string $psid, string $text,
  ?string $pageToken = null): array {
  $token = (string) ($pageToken ?: config('messenger.page_access_token'));
  if ($token === '') throw new RuntimeException('Messenger page token is not configured.');
  $url = rtrim((string) config('messenger.graph_base_url'), '/').'/'
   .trim((string) config('messenger.graph_version'), '/').'/'
   .rawurlencode($pageId).'/messages';
  $response = Http::withToken($token)->acceptJson()->timeout(10)->post($url, [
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
}
