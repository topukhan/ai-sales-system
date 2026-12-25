<?php
namespace App\Http\Controllers;
use App\Messenger\MessengerWebhookService;
use Illuminate\Http\Request;
class MessengerWebhookController extends Controller {
 public function verify(Request $r) {
  $token = (string) config('messenger.verify_token');
  $given = (string) $r->query('hub_verify_token', '');
  // PHP converts dots in query keys to underscores: hub.mode arrives hub_mode.
  if ($token === '' || $r->query('hub_mode') !== 'subscribe'
   || !hash_equals($token, $given)) {
   return response('Forbidden', 403);
  }
  return response((string) $r->query('hub_challenge', ''), 200)
   ->header('Content-Type', 'text/plain');
 }
 public function handle(Request $r, MessengerWebhookService $service) {
  $secret = (string) config('messenger.app_secret');
  $signature = (string) $r->header('X-Hub-Signature-256', '');
  // Signature is over raw bytes; verify before trusting parsed JSON.
  $expected = 'sha256='.hash_hmac('sha256', $r->getContent(), $secret);
  if ($secret === '' || !hash_equals($expected, $signature)) {
   return response()->json(['error' => 'Invalid signature'], 403);
  }
  $payload = json_decode($r->getContent(), true);
  if (!is_array($payload)) return response()->json(['error' => 'Invalid payload'], 400);
  // Sync in v1 (Topu decision: worker later). Dedup makes Meta retries safe.
  $service->process($payload);
  return response()->json(['status' => 'ok']);
 }
}
