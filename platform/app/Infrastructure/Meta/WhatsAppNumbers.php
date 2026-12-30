<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use App\Domain\Channels\Contracts\NumberAccess;
use App\Domain\Channels\Meta\MetaErrors;
use App\Domain\Channels\Meta\PageCheck;
use App\Domain\Channels\Sending\SendOutcome;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

final class WhatsAppNumbers implements NumberAccess
{
    /** Without both a number can be listed but not used, or used but not listed. */
    private const PERMISSIONS = ['whatsapp_business_management', 'whatsapp_business_messaging'];

    /** A hundred numbers each. */
    private const MAX_LIST_PAGES = 10;

    public function __construct(private readonly MetaGraph $graph) {}

    public function check(string $numberId, string $accountId, #[SensitiveParameter] string $accessToken): PageCheck
    {
        $result = $this->tokenProblem($accessToken) ?? $this->findNumber($numberId, $accountId, $accessToken);
        if (! $result->isConfirmed()) {
            Log::warning('Meta did not confirm a number.', ['number' => $numberId, 'reason' => $result->reason, 'code' => $result->code]);
        }

        return $result;
    }

    public function subscribe(string $accountId, #[SensitiveParameter] string $accessToken): ?string
    {
        $answer = $this->graph->post(rawurlencode($accountId).'/subscribed_apps', $accessToken, []);
        if ($answer->isOk() && ($answer->data['success'] ?? null) === true) {
            return null;
        }
        $code = $answer->code() ?? 'no_success';
        Log::warning('Meta does not send the events of a WhatsApp account.', ['account' => $accountId, 'code' => $code]);

        return $code;
    }

    /** Whether the token was made for our app and has the permissions. Null also when this cannot be asked. */
    private function tokenProblem(#[SensitiveParameter] string $token): ?PageCheck
    {
        $appId = (string) config('meta.app_id');
        $secret = (string) config('webhooks.meta_app_secret');
        if ($appId === '' || $secret === '') {
            return null;
        }
        $answer = $this->graph->get('debug_token', "{$appId}|{$secret}", ['input_token' => $token]);
        if (! $answer->isOk()) {
            // This request uses our own app ID and secret, so an error says nothing about the merchant's token.
            return null;
        }
        $facts = is_array($answer->data['data'] ?? null) ? $answer->data['data'] : [];

        return match (true) {
            ($facts['is_valid'] ?? null) !== true => new PageCheck('token_invalid'),
            (string) ($facts['app_id'] ?? '') !== $appId => new PageCheck('token_of_other_app'),
            array_diff(self::PERMISSIONS, (array) ($facts['scopes'] ?? [])) !== [] => new PageCheck('token_cannot_use_whatsapp'),
            default => null,
        };
    }

    /** The list of the account's numbers, read with the merchant's token, proves both at once. */
    private function findNumber(string $numberId, string $accountId, #[SensitiveParameter] string $token): PageCheck
    {
        $query = ['fields' => 'id', 'limit' => '100'];
        for ($page = 0; $page < self::MAX_LIST_PAGES; $page++) {
            $answer = $this->graph->get(rawurlencode($accountId).'/phone_numbers', $token, $query);
            if (! $answer->isOk() || ! is_array($answer->data['data'] ?? null)) {
                return $this->unanswered($answer);
            }
            foreach ($answer->data['data'] as $number) {
                if (is_array($number) && (string) ($number['id'] ?? '') === $numberId) {
                    return new PageCheck(null);
                }
            }
            $after = $answer->data['paging']['cursors']['after'] ?? null;
            if (! isset($answer->data['paging']['next']) || ! is_string($after)) {
                break;
            }
            $query['after'] = $after;
        }

        return new PageCheck('number_of_other_account');
    }

    private function unanswered(MetaAnswer $answer): PageCheck
    {
        $outcome = $answer->error === null ? null : MetaErrors::outcome($answer->error, (int) $answer->status);

        return match ($outcome) {
            SendOutcome::NeedsReconnect => new PageCheck('token_invalid', $answer->error),
            SendOutcome::Refused => new PageCheck('account_not_reachable', $answer->error),
            default => new PageCheck(PageCheck::UNREACHABLE, $answer->code() ?? 'no_list'),
        };
    }
}
