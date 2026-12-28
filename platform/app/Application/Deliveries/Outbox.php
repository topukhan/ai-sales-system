<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Models\MessageDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The only place that writes a message to a customer. The message and its delivery are always saved together, in the
 * transaction of the caller, who holds the lock on the conversation.
 */
final class Outbox
{
    /** How late the job may be before the scheduler looks after the delivery. */
    private const GRACE_SECONDS = 60;

    public function __construct(
        private readonly DeliveryCheck $check,
        private readonly DeliveryResults $results,
        private readonly DeliveryQueue $queue,
    ) {}

    /** @param  array<string, mixed>  $message  More columns of the message. */
    public function add(Conversation $chat, MessageOrigin $origin, string $text, array $message = []): Message
    {
        $delivery = $this->save($chat, $origin, ['body' => $text] + $message, []);
        $refusal = $this->check->refusal($chat, $delivery);
        if ($refusal !== null) {
            $this->results->skip($chat, $delivery, $refusal);
        } elseif ($delivery->channel->canSend()) {
            $delivery->update(['next_check_at' => now()->addSeconds(self::GRACE_SECONDS)]);
            DB::afterCommit(fn () => $this->queue->push((int) $chat->id));
        }

        return $delivery->message->setRelation('delivery', $delivery);
    }

    /**
     * A person answered in the channel's own inbox, for example on Facebook. The customer has it already.
     *
     * @param  int  $readThroughMessageId  The last thing the customer had written by then.
     */
    public function recordSentElsewhere(Conversation $chat, InboundEvent $echo, int $readThroughMessageId): Message
    {
        return $this->save($chat, MessageOrigin::Member, [
            'body' => $echo->text,
            'attachments' => $echo->attachments === [] ? null : $echo->attachments,
            'sent_at_ms' => $echo->sentAtMs,
            'read_through_message_id' => $readThroughMessageId,
            'metadata' => ['written_in' => 'channel_inbox'],
        ], ['state' => DeliveryState::Sent, 'provider_message_id' => $echo->messageId, 'sent_at_ms' => $echo->sentAtMs])->message;
    }

    /** Ends what the chat has overtaken: replies nobody needs any more. */
    public function skipOutdated(Conversation $chat): void
    {
        $waiting = MessageDelivery::query()->where('conversation_id', $chat->id)->waiting()->orderBy('id')->lockForUpdate()->get();
        foreach ($waiting as $delivery) {
            $refusal = $this->check->refusal($chat, $delivery);
            if ($refusal !== null) {
                $this->results->skip($chat, $delivery, $refusal);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $delivery
     */
    private function save(Conversation $chat, MessageOrigin $origin, array $message, array $delivery): MessageDelivery
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A message and its delivery must be saved in one transaction.');
        }

        $owner = ['tenant_id' => $chat->tenant_id, 'shop_id' => $chat->shop_id, 'conversation_id' => $chat->id, 'channel_id' => $chat->channel_id];
        $saved = Message::query()->create($owner + ['role' => $origin->role()] + $message);

        return MessageDelivery::query()->create($owner + $delivery + [
            'message_id' => $saved->id,
            'reference' => (string) Str::uuid(),
            'origin' => $origin,
            'state' => DeliveryState::Pending,
        ])->setRelation('message', $saved);
    }
}
