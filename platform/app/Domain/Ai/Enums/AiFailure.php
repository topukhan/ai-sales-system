<?php

declare(strict_types=1);

namespace App\Domain\Ai\Enums;

/** Why the AI gave no answer. The value is stored and shown; nothing a provider wrote goes with it. */
enum AiFailure: string
{
    case KeyRefused = 'ai_key_refused';
    case ModelUnknown = 'ai_model_unknown';
    case LimitReached = 'ai_limit_reached';
    /** Down, unreachable or too slow. */
    case ProviderUnavailable = 'ai_provider_unavailable';
    case AnswerUnusable = 'ai_answer_unusable';
    /** A tool could not read the products from the merchant's own source. */
    case CatalogUnavailable = 'catalog_source_unavailable';

    /** Waiting cannot repair it: only the merchant can. */
    public function isPermanent(): bool
    {
        return $this === self::KeyRefused || $this === self::ModelUnknown;
    }
}
