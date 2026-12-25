<?php
namespace App\Messenger;
interface MessengerClient {
 /** @return array{message_id:?string} */
 public function sendText(string $pageId, string $psid, string $text): array;
}
