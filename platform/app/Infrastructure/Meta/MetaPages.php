<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use App\Domain\Channels\Contracts\PageAccess;
use App\Domain\Channels\Meta\MetaErrors;
use App\Domain\Channels\Meta\PageCheck;
use App\Domain\Channels\Sending\SendOutcome;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

final class MetaPages implements PageAccess
{
    /** What we need to hear about: messages, buttons, answers from outside, what arrived, what was read, and ads. */
    private const FIELDS = 'messages,messaging_postbacks,message_echoes,message_deliveries,message_reads,messaging_referrals';

    public function __construct(private readonly MetaGraph $graph) {}

    public function check(string $pageId, #[SensitiveParameter] string $accessToken): PageCheck
    {
        $appId = (string) config('meta.app_id');
        $secret = (string) config('webhooks.meta_app_secret');

        $result = $appId !== '' && $secret !== ''
            ? $this->askAboutToken($pageId, $accessToken, $appId, $secret)
            : $this->askWithToken($pageId, $accessToken);
        if (! $result->isConfirmed()) {
            Log::warning('Meta did not confirm a page.', ['page' => $pageId, 'reason' => $result->reason, 'code' => $result->code]);
        }

        return $result;
    }

    public function subscribe(string $pageId, #[SensitiveParameter] string $accessToken): ?string
    {
        $answer = $this->graph->post(rawurlencode($pageId).'/subscribed_apps', $accessToken, ['subscribed_fields' => self::FIELDS]);
        if ($answer->isOk() && ($answer->data['success'] ?? null) === true) {
            return null;
        }
        $code = $answer->code() ?? 'no_success';
        Log::warning('Meta does not send the events of a page.', ['page' => $pageId, 'code' => $code]);

        return $code;
    }

    /** The better question: it also says whether the token was made for our app and may send messages. */
    private function askAboutToken(string $pageId, #[SensitiveParameter] string $token, string $appId, #[SensitiveParameter] string $secret): PageCheck
    {
        $answer = $this->graph->get('debug_token', "{$appId}|{$secret}", ['input_token' => $token]);
        if (! $answer->isOk()) {
            // This request uses our own app ID and secret, so an error says nothing about the merchant's token.
            return $this->askWithToken($pageId, $token);
        }

        $facts = is_array($answer->data['data'] ?? null) ? $answer->data['data'] : [];

        return match (true) {
            ($facts['is_valid'] ?? null) !== true => new PageCheck('token_invalid'),
            strtoupper((string) ($facts['type'] ?? '')) !== 'PAGE' => new PageCheck('token_not_for_page'),
            (string) ($facts['app_id'] ?? '') !== $appId => new PageCheck('token_of_other_app'),
            ! in_array('pages_messaging', (array) ($facts['scopes'] ?? []), true) => new PageCheck('token_cannot_send'),
            isset($facts['profile_id']) => new PageCheck((string) $facts['profile_id'] === $pageId ? null : 'token_of_other_page'),
            default => $this->askWithToken($pageId, $token),
        };
    }

    /** With the access token of a page, "me" is the page. */
    private function askWithToken(string $pageId, #[SensitiveParameter] string $token): PageCheck
    {
        $answer = $this->graph->get('me', $token, ['fields' => 'id']);
        if ($answer->isOk() && isset($answer->data['id'])) {
            return new PageCheck((string) $answer->data['id'] === $pageId ? null : 'token_of_other_page');
        }

        $outcome = $answer->error === null ? null : MetaErrors::outcome($answer->error, (int) $answer->status);

        return match ($outcome) {
            SendOutcome::NeedsReconnect => new PageCheck('token_invalid', $answer->error),
            SendOutcome::Refused => new PageCheck('question_refused', $answer->error),
            default => new PageCheck(PageCheck::UNREACHABLE, $answer->code() ?? 'no_page_id'),
        };
    }
}
