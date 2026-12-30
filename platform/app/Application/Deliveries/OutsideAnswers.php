<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Conversations\AiOutage;
use App\Application\Conversations\ConversationAudit;
use App\Application\Conversations\Handoffs;
use App\Application\Conversations\NewChats;
use App\Application\Conversations\Turns\TurnQueue;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\WaitingReason;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Database\Eloquent\Builder;

/**
 * Somebody answered the customer outside this application, for example in Facebook's own inbox. That answers what the
 * customer had asked by then, but it does not switch the AI off for the chat: only a member does that here.
 */
final class OutsideAnswers
{
    public function __construct(
        private readonly Outbox $outbox,
        private readonly Handoffs $handoffs,
        private readonly NewChats $newChats,
    ) {}

    public function record(WebhookEvent $event, ChannelIdentity $identity, InboundEvent $echo): void
    {
        $chat = $this->lockChat($event, $identity);
        $read = (int) $this->customerMessages($chat)->where('sent_at_ms', '<=', $echo->sentAtMs)->max('id');
        $message = $this->outbox->recordSentElsewhere($chat, $echo, $read);
        ConversationAudit::write($chat, 'message.sent_outside', ['message_id' => (int) $message->id, 'provider_message_id' => $echo->messageId]);

        $isAllAnswered = $this->customerMessages($chat)->where('id', '>', $read)->doesntExist();
        if ($isAllAnswered && $chat->inbox_status !== InboxStatus::Closed->value) {
            $chat->update([
                ...TurnQueue::none(),
                ...AiOutage::none(),
                'answered_through_message_id' => max($read, (int) $chat->answered_through_message_id),
                'inbox_status' => InboxStatus::WaitingCustomer->value,
                'waiting_reason' => null,
            ]);
            $this->handoffs->answered($chat);
        } elseif ($chat->waiting_reason === WaitingReason::UNCONFIRMED_SEND) {
            // A person has acted, also where the customer has written more since.
            $chat->update(WaitingReason::afterwards($chat, InboxStatus::Open));
        }
        $this->outbox->skipOutdated($chat);
    }

    /** The newest chat, open or closed: an answer from outside opens nothing again. */
    private function lockChat(WebhookEvent $event, ChannelIdentity $identity): Conversation
    {
        $chats = Conversation::query()->where('channel_identity_id', $identity->id);
        $id = (clone $chats)->where('inbox_status', '!=', InboxStatus::Closed->value)->max('id') ?? $chats->max('id');

        return $id === null
            ? $this->newChats->startFor($identity)
            : Conversation::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /** @return Builder<Message> */
    private function customerMessages(Conversation $chat): Builder
    {
        return Message::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->where('role', 'customer');
    }
}
