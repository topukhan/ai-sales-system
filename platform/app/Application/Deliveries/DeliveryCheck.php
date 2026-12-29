<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Conversations\AiOutage;
use App\Application\Messaging\AutoReply;
use App\Application\Messaging\MessagingSettings;
use App\Domain\Channels\Enums\ChannelConnection;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Models\MessageDelivery;

/**
 * May this message still go out? Asked when it is written and again directly before it is sent, always while the
 * conversation is locked. What a person wrote is only stopped by the channel, never by what happens in the chat.
 */
final class DeliveryCheck
{
    /** Meta: a business may answer until 24 hours after the customer's last message. */
    private const WINDOW_HOURS = 24;

    public function __construct(private readonly MessagingSettings $settings) {}

    /** @return ?string The reason why not. */
    public function refusal(Conversation $chat, MessageDelivery $delivery): ?string
    {
        if (! $delivery->channel->belongsToMeta()) {
            // A website shows what is in the chat. Nothing is sent to it.
            return null;
        }
        $outdated = match ($delivery->origin) {
            MessageOrigin::Ai => $this->outdated($chat, $delivery->message),
            MessageOrigin::System => $this->needless($chat, $delivery->message),
            MessageOrigin::Member => null,
        };

        return $outdated ?? $this->channelRefusal($chat, $delivery->channel);
    }

    /** @return ?string Why the channel would not take a message of a person now. */
    public function channelRefusalFor(Conversation $chat, Channel $channel): ?string
    {
        return $channel->belongsToMeta() ? $this->channelRefusal($chat, $channel) : null;
    }

    private function outdated(Conversation $chat, Message $reply): ?string
    {
        return match (true) {
            $chat->handling_mode !== HandlingMode::Ai->value => 'human_takeover',
            $chat->inbox_status === InboxStatus::Closed->value => 'chat_closed',
            Message::customerWroteAfter($chat, (int) $reply->read_through_message_id) => 'newer_message',
            Message::personAnswered($chat, (int) $reply->read_through_message_id) => 'answered_by_person',
            // Somebody took the chat over and gave it back while the reply waited.
            (int) $chat->answered_through_message_id > (int) $reply->read_through_message_id => 'human_takeover',
            $this->settings->autoReply() === AutoReply::Off => 'auto_reply_off',
            default => null,
        };
    }

    /**
     * With automatic replies off nothing leaves on its own, our own texts included. Otherwise facts are sent whatever
     * happens in the chat. Only an apology or the notice of an outage makes no sense once the wait is over.
     */
    private function needless(Conversation $chat, Message $fact): ?string
    {
        if ($this->settings->autoReply() === AutoReply::Off) {
            return 'auto_reply_off';
        }
        if (($fact->metadata['kind'] ?? null) === AiOutage::NOTICE) {
            return $chat->ai_outage_id === $fact->metadata['outage_id'] ? null : 'wait_is_over';
        }
        if (($fact->metadata['kind'] ?? null) !== HandoffEpisode::APOLOGY) {
            return null;
        }
        $episode = HandoffEpisode::query()->where('conversation_id', $chat->id)->where('episode_id', $fact->metadata['episode_id'])->firstOrFail();

        return $episode->needsApology() ? null : 'wait_is_over';
    }

    private function channelRefusal(Conversation $chat, Channel $channel): ?string
    {
        return match (true) {
            ! $this->isInWindow($chat) => 'window_closed',
            ! $channel->canSend() => 'channel_cannot_send',
            // Not confirmed is different: then the message waits, because the merchant is about to connect it.
            $channel->status !== 'active' && $channel->connection === ChannelConnection::Confirmed => 'channel_off',
            default => null,
        };
    }

    /** The window belongs to the customer, who may have written in a newer chat than this one. */
    private function isInWindow(Conversation $chat): bool
    {
        return Conversation::query()->where('tenant_id', $chat->tenant_id)->where('channel_identity_id', $chat->channel_identity_id)
            ->where('last_customer_message_at', '>', now()->subHours(self::WINDOW_HOURS))->exists();
    }
}
