<?php
namespace App\Messenger;
interface MessengerClient {
 /** @return array{message_id:?string} */
 // $pageToken is the merchant page's decrypted token; null = platform
 // env fallback (migration path for the first single page only).
 public function sendText(string $pageId, string $psid, string $text,
  ?string $pageToken = null, array $quickReplies = []): array;
 /**
  * Validate a merchant-supplied page token against Graph before saving.
  * With platform MESSENGER_APP_ID + MESSENGER_APP_SECRET configured:
  * GET /debug_token (app access token) and require data.is_valid,
  * type PAGE, profile_id == $pageId, app_id == ours, and the
  * pages_messaging scope. Without app credentials, fall back to
  * GET /me?fields=id with the token itself (page token resolves to the
  * page; /{page_id} needs pages_read_engagement, and fields=name is
  * rejected with Graph error 100 for page tokens in v25).
  * Never throws for a bad token and never returns/logs the token, the
  * app secret, or the raw Graph body.
  * @return array{ok:bool,page_id:?string,name:?string,error:?string}
  *         error: invalid|mismatch|not_page|wrong_app|missing_scope|
  *         unavailable when ok=false.
  */
 public function validatePageToken(string $pageId, string $token): array;
}
