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
    /** It asked for tools again and again. */
    case TooManyToolRounds = 'ai_tool_rounds';
    /** A tool could not read the products from the merchant's own source. */
    case CatalogUnavailable = 'catalog_source_unavailable';
}
