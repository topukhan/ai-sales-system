<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Conversations\ChatLock;
use App\Application\Messaging\WorkFailed;
use App\Domain\Channels\Enums\ChannelConnection;
use App\Domain\Channels\Sending\ChannelSenders;
use App\Domain\Channels\Sending\OutgoingMessage;
use App\Domain\Channels\Sending\SendOutcome;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the messages of one chat, one at a time and in their order: check and claim while the chat is locked, send
 * without any lock, then write down the answer. A claimed delivery is never sent a second time, whatever happens.
 */
final class DeliverySender
{
    public function __construct(
        private readonly ChatLock $chats,
        private readonly DeliveryCheck $check,
        private readonly DeliveryResults $results,
        private readonly DeliveryQueue $queue,
        private readonly ChannelHealth $health,
        private readonly ChannelSenders $senders,
    ) {}

    public function sendNext(int $conversationId): void
    {
        [$delivery, $message] = $this->chats->run($conversationId, $this->claimNext(...)) ?? [null, null];
        if ($delivery === null) {
            return;
        }

        $result = $this->senders->for($delivery->channel->type)->send($message);

        if ($result->outcome === SendOutcome::NeedsReconnect) {
            $this->health->tokenRefused($delivery->channel, $result->code);
        }

        try {
            $this->chats->run($conversationId, fn (Conversation $chat, ?ChannelIdentity $identity) => $this->results->record(
                $chat, $identity, MessageDelivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail(), (string) $delivery->claim, $result,
            ), withIdentity: true);
        } catch (Throwable $e) {
            // The delivery stays claimed. When the claim is over it becomes unknown, and it is not sent again.
            report(WorkFailed::during("Saving the answer to delivery {$delivery->id}", $e));

            return;
        }

        $this->pushNext($conversationId);
    }

    /** For the scheduler: an attempt that nobody finished, or an unknown one that got no echo. */
    public function settleSilence(int $deliveryId): void
    {
        $conversationId = (int) MessageDelivery::query()->whereKey($deliveryId)->valueOrFail('conversation_id');
        $this->chats->run($conversationId, function (Conversation $chat) use ($deliveryId): void {
            $delivery = MessageDelivery::query()->whereKey($deliveryId)->lockForUpdate()->firstOrFail();
            if (! $delivery->claimIsOver()) {
                return;
            }
            if ($delivery->state === DeliveryState::Sending) {
                $this->results->unknown($chat, $delivery);
            }
            if ($delivery->state === DeliveryState::Unknown) {
                $this->results->stillUnknown($chat, $delivery);
            }
        });
        $this->pushNext($conversationId);
    }

    /** @return ?array{MessageDelivery, OutgoingMessage} Claimed for this process. Null: nothing may be sent now. */
    private function claimNext(Conversation $chat): ?array
    {
        while ($delivery = $this->oldestUnfinished($chat)) {
            if ($delivery->state === DeliveryState::Sending || $delivery->not_before?->isFuture()) {
                // The next one waits too, or the customer would read the messages in the wrong order.
                return null;
            }

            $refusal = $this->check->refusal($chat, $delivery);
            if ($refusal !== null) {
                $this->results->skip($chat, $delivery, $refusal);

                continue;
            }
            if ($delivery->channel->connection !== ChannelConnection::Confirmed || ! $delivery->channel->canSend()) {
                return null;
            }

            $now = now();
            $delivery->moveTo(DeliveryState::Sending, [
                'claim' => (string) Str::uuid(),
                'claimed_at' => $now,
                'attempts' => $delivery->attempts + 1,
                'next_check_at' => $now->copy()->addSeconds(MessageDelivery::CLAIM_SECONDS),
            ]);

            return [$delivery, new OutgoingMessage(
                pageId: (string) $delivery->channel->external_identifier,
                accessToken: (string) $delivery->channel->encrypted_credentials,
                recipientId: (string) $chat->channelIdentity->external_user_id,
                text: (string) $delivery->message->body,
                reference: $delivery->reference,
                quickReplies: $delivery->message->metadata['quick_replies'] ?? [],
            )];
        }

        return null;
    }

    private function oldestUnfinished(Conversation $chat): ?MessageDelivery
    {
        return MessageDelivery::query()->where('conversation_id', $chat->id)
            ->whereIn('state', [...DeliveryState::waiting(), DeliveryState::Sending])->orderBy('id')->lockForUpdate()->first();
    }

    private function pushNext(int $conversationId): void
    {
        $next = MessageDelivery::query()->where('conversation_id', $conversationId)->waiting()->orderBy('id')->first();
        if ($next !== null && $next->channel->connection === ChannelConnection::Confirmed && $next->channel->canSend()) {
            $this->queue->push($conversationId, $next->not_before);
        }
    }
}
