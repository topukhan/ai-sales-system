<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Deliveries\DeliveryText;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MerchantQuestion;

/** A question as the inbox shows it: what was asked, the answer, and whether the customer got it. */
final class QuestionView
{
    private const SHOWN = 20;

    /** @return list<array<string, mixed>> Oldest first. */
    public static function all(Conversation $chat): array
    {
        return MerchantQuestion::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->with(['answeredBy:id,name', 'answerMessage.delivery'])->orderByDesc('id')->limit(self::SHOWN)->get()->reverse()->values()
            ->map(static fn (MerchantQuestion $question): array => self::of($question, $chat))->all();
    }

    /** @return array<string, mixed> */
    public static function of(MerchantQuestion $question, Conversation $chat): array
    {
        $delivery = $question->answerMessage?->delivery;

        return [
            'id' => (int) $question->id,
            'question' => $question->question,
            'state' => $question->state,
            'answer' => $question->answer,
            'answered_by' => $question->answeredBy?->name,
            'answered_at' => $question->answered_at?->toIso8601String(),
            // Why an answer given now would not reach the customer.
            'blocked' => $question->state === MerchantQuestion::OPEN && $question->interrupted_by !== null
                ? DeliveryText::skipped($question->interrupted_by) : null,
            'delivery' => $question->not_sent_reason !== null
                ? DeliveryText::skipped($question->not_sent_reason)
                : ($delivery === null ? null : DeliveryText::of($delivery, $chat->channel)['label']),
        ];
    }
}
