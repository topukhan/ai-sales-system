<?php

declare(strict_types=1);

namespace App\Domain\Ai\Enums;

/** Why a text of the AI was not sent. The value is stored and told to the model; the text itself never is. */
enum RefusalReason: string
{
    case UnknownNumber = 'number_not_known';
    case RefundClaim = 'refund_claim';
    case DiscountClaim = 'discount_claim';
    case PaymentClaim = 'payment_claim';
    case OrderClaim = 'order_claim';
    /** It says when the shop will answer or deliver: nobody has promised that. */
    case TimePromise = 'time_promise';
    case Praise = 'praise';
    case SystemText = 'system_text';
    case TooLong = 'too_long';
    /** It asked for tools again and again, and never answered. */
    case ToolRounds = 'ai_tool_rounds';
}
