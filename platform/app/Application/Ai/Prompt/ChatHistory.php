<?php

declare(strict_types=1);

namespace App\Application\Ai\Prompt;

use App\Application\Conversations\Turns\TurnReader;
use App\Domain\Ai\DTOs\AiMessage;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Turns\Turn;
use Illuminate\Database\Eloquent\Builder;

/** The recent messages of a chat, and after them what the turn has to answer. */
final class ChatHistory
{
    private const EARLIER = 10;

    /** @return list<AiMessage> */
    public function for(Turn $turn): array
    {
        $said = Message::query()->where('tenant_id', $turn->tenantId)->where('shop_id', $turn->shopId)
            ->where('conversation_id', $turn->conversationId)->where('id', '<=', $turn->throughMessageId)
            ->where(static fn (Builder $q): Builder => $q->where('role', '!=', 'customer')->orWhere('id', '<=', $turn->afterMessageId))
            // What never reached the customer was not said.
            ->whereDoesntHave('delivery', static fn (Builder $q): Builder => $q->whereIn('state', [DeliveryState::Skipped, DeliveryState::FailedPermanent]));
        $earlier = Message::withoutTotalPresses($said)->orderByDesc('sent_at_ms')->orderByDesc('id')->limit(self::EARLIER)->get()->reverse()->values()
            ->map(static fn (Message $message): AiMessage => new AiMessage(self::author($message), TurnReader::asText($message)))->all();

        return [...$earlier, ...array_map(static fn (string $text): AiMessage => new AiMessage(AiMessage::CUSTOMER, $text), $turn->customerMessages)];
    }

    private static function author(Message $message): string
    {
        return match ($message->role) {
            'customer' => AiMessage::CUSTOMER,
            'assistant' => AiMessage::AI,
            'merchant' => AiMessage::PERSON,
            default => AiMessage::SYSTEM,
        };
    }
}
