<?php

declare(strict_types=1);

namespace App\Application\Conversations\Turns;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Orders\TotalButton;

/** Collects what a turn answers. Call it while the conversation is locked, so that no message is missed. */
final class TurnReader
{
    private const MAX_MESSAGES = 20;

    /** @return ?Turn Null when every customer message is answered. */
    public function read(Conversation $conversation): ?Turn
    {
        $messages = Message::query()->where('tenant_id', $conversation->tenant_id)->where('conversation_id', $conversation->id)
            ->where('role', 'customer')->where('id', '>', (int) $conversation->answered_through_message_id)
            ->orderByDesc('sent_at_ms')->orderByDesc('id')->limit(self::MAX_MESSAGES)->get()->reverse()
            // Confirming a total is no word of the customer's about anything else.
            ->reject(static fn (Message $message): bool => TotalButton::pressedIn($message) !== null);

        return $messages->isEmpty() ? null : new Turn(
            tenantId: (int) $conversation->tenant_id,
            shopId: (int) $conversation->shop_id,
            conversationId: (int) $conversation->id,
            afterMessageId: (int) $conversation->answered_through_message_id,
            throughMessageId: (int) $messages->max('id'),
            customerMessages: array_values($messages->map(self::asText(...))->all()),
        );
    }

    /** What a message says to a reader that sees only text. */
    public static function asText(Message $message): string
    {
        $types = array_map(static fn (array $attachment): string => "[{$attachment['type']}]", $message->attachments ?? []);

        return trim(implode(' ', [...$types, $message->body]));
    }
}
