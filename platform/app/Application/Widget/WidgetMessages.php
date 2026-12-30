<?php

declare(strict_types=1);

namespace App\Application\Widget;

use App\Application\Conversations\ChatLock;
use App\Application\Deliveries\DeliveryResults;
use App\Application\Deliveries\Outbox;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the chat box shows. Nothing is sent to a website: the visitor's browser asks, and a message counts as sent only
 * once the browser says that it has shown it.
 */
final class WidgetMessages
{
    private const PAGE = 100;

    public function __construct(
        private readonly ChatLock $chats,
        private readonly Outbox $outbox,
        private readonly DeliveryResults $results,
    ) {}

    /** @return array{chat: string, messages: list<array<string, mixed>>} All chats of this visitor, oldest first. */
    public function after(ChannelIdentity $visitor, int $afterId): array
    {
        $chats = $this->chatsOf($visitor)->orderBy('id')->get(['id', 'inbox_status']);
        $messages = $chats->flatMap(fn (Conversation $chat): Collection => $this->chats->run((int) $chat->id, function (Conversation $locked) use ($afterId): Collection {
            // A reply that the chat has overtaken is not shown any more.
            $this->outbox->skipOutdated($locked);

            return $this->shown($locked, $afterId);
        }));

        return [
            'chat' => $chats->last()?->inbox_status === InboxStatus::Closed->value ? 'closed' : 'open',
            'messages' => array_values($messages->sortBy('id')->take(self::PAGE)->map(self::view(...))->all()),
        ];
    }

    /** The browser has shown everything up to this message. */
    public function seen(ChannelIdentity $visitor, int $throughId): void
    {
        $waiting = MessageDelivery::query()->whereIn('conversation_id', $this->chatsOf($visitor)->select('id'))
            ->where('message_id', '<=', $throughId)->where('state', DeliveryState::Pending);

        foreach ((clone $waiting)->distinct()->pluck('conversation_id') as $chatId) {
            $this->chats->run((int) $chatId, function (Conversation $chat, ChannelIdentity $identity) use ($waiting): void {
                foreach ((clone $waiting)->where('conversation_id', $chat->id)->orderBy('id')->lockForUpdate()->get() as $delivery) {
                    // It was on the screen before this request, so before anything the request brings.
                    $this->results->proven($chat, $identity, $delivery, "web-{$delivery->id}", now()->getTimestampMs() - 1);
                }
            }, withIdentity: true);
        }
    }

    /** @return Builder<Conversation> */
    private function chatsOf(ChannelIdentity $visitor): Builder
    {
        return Conversation::query()->where('tenant_id', $visitor->tenant_id)->where('channel_identity_id', $visitor->id);
    }

    /** @return Collection<int, Message> */
    private function shown(Conversation $chat, int $afterId): Collection
    {
        return Message::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->where('id', '>', $afterId)
            ->whereDoesntHave('delivery', static fn (Builder $q): Builder => $q->whereIn('state', [DeliveryState::Skipped, DeliveryState::FailedPermanent]))
            ->orderBy('id')->limit(self::PAGE)->get()->toBase();
    }

    /** @return array<string, mixed> Nothing about who in the shop wrote, or how. */
    private static function view(Message $message): array
    {
        $isOwn = $message->role === 'customer';

        return [
            'id' => (int) $message->id,
            'from' => $isOwn ? 'customer' : 'shop',
            'text' => (string) $message->body,
            'sent_at_ms' => (int) $message->sent_at_ms,
        ] + ($isOwn
            ? ['key' => $message->channel_message_id]
            : ['buttons' => $message->metadata['quick_replies'] ?? []]);
    }
}
