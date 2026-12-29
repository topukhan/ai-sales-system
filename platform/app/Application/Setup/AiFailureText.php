<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Ai\Enums\AiFailure;
use App\Domain\Tenancy\Models\Shop;
use Illuminate\Support\Carbon;

/** What the setup page says about the last failure of a shop's AI: our words for a code, never the provider's. */
final class AiFailureText
{
    /** @return ?array{message: string, since: string} */
    public static function of(Shop $shop): ?array
    {
        // Read again: the model given in may be older than the last turn.
        $saved = Shop::query()->where('tenant_id', $shop->tenant_id)->whereKey($shop->id)->first(['ai_failure_code', 'ai_failing_since']);
        $failure = AiFailure::tryFrom((string) $saved?->ai_failure_code);

        return $failure === null ? null : [
            'message' => match ($failure) {
                AiFailure::KeyRefused => 'The AI provider refused the key.',
                AiFailure::ModelUnknown => 'The AI provider does not know the model.',
                AiFailure::LimitReached => 'The limit of your AI key is reached.',
                AiFailure::ProviderUnavailable => 'The AI provider did not answer.',
                AiFailure::AnswerUnusable => 'The answer of the AI could not be used.',
                AiFailure::CatalogUnavailable => 'The products could not be read from your source.',
            },
            'since' => Carbon::parse($saved->ai_failing_since)->toIso8601String(),
        ];
    }
}
