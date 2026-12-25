<?php
namespace App\Messenger;
interface MessengerClient {
 /** @return array{message_id:?string} */
 // $pageToken is the merchant page's decrypted token; null = platform
 // env fallback (migration path for the first single page only).
 public function sendText(string $pageId, string $psid, string $text,
  ?string $pageToken = null): array;
}
