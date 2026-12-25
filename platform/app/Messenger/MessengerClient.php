<?php
namespace App\Messenger;
interface MessengerClient {
 /** @return array{message_id:?string} */
 // $pageToken is the merchant page's decrypted token; null = platform
 // env fallback (migration path for the first single page only).
 public function sendText(string $pageId, string $psid, string $text,
  ?string $pageToken = null): array;
 /**
  * Validate a merchant-supplied page token against Graph before saving:
  * GET /{page_id}?fields=id,name with the token. Never throws for a bad
  * token and never returns/logs the token or the raw Graph body.
  * @return array{ok:bool,page_id:?string,name:?string,error:?string}
  *         error: invalid|mismatch|unavailable when ok=false.
  */
 public function validatePageToken(string $pageId, string $token): array;
}
