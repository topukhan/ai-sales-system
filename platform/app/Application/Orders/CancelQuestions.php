<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Conversations\ServerTexts;
use App\Domain\Ai\Words\ChangeWords;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\CancelButton;
use App\Domain\Orders\Models\Order;

/**
 * "Do you want to cancel?", and whether what the customer wrote next is a yes to it. The order keeps the customer
 * message that was answered with the question.
 */
final class CancelQuestions
{
    private const KIND = 'order_cancel_question';

    /** @return array{string, array<string, mixed>} The question as a message: its text, and what is stored with it. */
    public function message(Conversation $chat, Order $order): array
    {
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        $button = static fn (string $title, bool $isKeep): array => [
            'title' => OrderTexts::get($title, $language),
            'payload' => CancelButton::of((int) $order->id, $isKeep)->payload(),
        ];

        return [
            OrderTexts::get(OrderTexts::ASK_CANCEL, $language, [':order' => (string) $order->id]),
            ['kind' => self::KIND, 'cancel_order_id' => (int) $order->id, 'quick_replies' => [
                $button(OrderTexts::BUTTON_CANCEL, false), $button(OrderTexts::BUTTON_KEEP, true),
            ]],
        ];
    }

    /** The question was the last answer of the chat: after other talk, a yes is no answer to it. */
    public function wasJustAsked(Conversation $chat, Order $order): bool
    {
        return $order->cancel_requested_message_id !== null
            && $order->cancel_requested_message_id === (int) $chat->answered_through_message_id;
    }

    /**
     * The same evidence as for a yes to a quote: the channel took the question, and everything of the turn was written
     * after it. And nothing in it says more than yes.
     */
    public function isAnsweredWithYes(Conversation $chat, Order $order, int $turnMessageId): bool
    {
        if (! $this->wasJustAsked($chat, $order)) {
            return false;
        }
        $delivery = Message::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('read_through_message_id', $order->cancel_requested_message_id)->where('metadata->kind', self::KIND)
            ->where('metadata->cancel_order_id', (int) $order->id)->orderByDesc('id')->first()?->delivery;
        $turn = Message::withoutTotalPresses(Message::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('role', 'customer')->where('id', '>', (int) $chat->answered_through_message_id)->where('id', '<=', $turnMessageId))
            ->get(['body', 'sent_at_ms']);

        return $delivery !== null && $delivery->state->isSent() && $delivery->sent_at_ms !== null && $turn->isNotEmpty()
            && $turn->min('sent_at_ms') > $delivery->sent_at_ms
            && $turn->contains(static fn (Message $message): bool => trim((string) $message->body) !== '')
            && ! $turn->contains(static fn (Message $message): bool => ChangeWords::stopsCancel((string) $message->body, (int) $order->id));
    }
}
