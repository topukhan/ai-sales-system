<?php

declare(strict_types=1);

namespace App\Application\Channels\Inbound;

use App\Application\Conversations\ConversationAudit;
use App\Application\Conversations\NewChats;
use App\Application\Conversations\Turns\TurnQueue;
use App\Application\Orders\PaymentClaims;
use App\Application\Orders\TotalAgreement;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\AdAttribution;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Orders\CancelButton;
use App\Domain\Orders\QuoteButton;
use App\Domain\Orders\TotalButton;
use Carbon\CarbonImmutable;

/**
 * Finds the chat an event belongs to and writes into it. Lock order: tenant (by the caller), the customer's identity
 * at the channel, then the conversation. The identity row is what makes two first messages wait for each other.
 */
final class CustomerConversations
{
    public function __construct(
        private readonly TurnQueue $turns,
        private readonly NewChats $newChats,
        private readonly PaymentClaims $claims,
        private readonly TotalAgreement $agreements,
    ) {}

    /**
     * On its own, before the transaction. Inside it, two processes that insert the same identity would each keep a
     * lock the other one needs.
     */
    public function ensureIdentity(WebhookEvent $event, string $externalUserId): void
    {
        $customer = ['tenant_id' => $event->tenant_id, 'channel_id' => $event->channel_id, 'external_user_id' => $externalUserId];
        if (ChannelIdentity::query()->where($customer)->doesntExist()) {
            ChannelIdentity::query()->insertOrIgnore($customer + [
                'shop_id' => $event->shop_id,
                'link_status' => 'unlinked',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** The newest chat that is not closed, or a new one. */
    public function lockOpenOne(WebhookEvent $event, string $externalUserId): Conversation
    {
        $identity = ChannelIdentity::query()->where('tenant_id', $event->tenant_id)->where('channel_id', $event->channel_id)
            ->where('external_user_id', $externalUserId)->lockForUpdate()->firstOrFail();

        $id = Conversation::query()->where('tenant_id', $event->tenant_id)->where('channel_identity_id', $identity->id)
            ->where('inbox_status', '!=', InboxStatus::Closed->value)->max('id');
        $conversation = $id === null ? null : Conversation::query()->whereKey($id)->lockForUpdate()->first();

        // Somebody may have closed it while this process waited for the lock.
        return $conversation !== null && $conversation->inbox_status !== InboxStatus::Closed->value
            ? $conversation
            : $this->newChats->startFor($identity);
    }

    /** @return bool True when an automatic reply may follow. */
    public function addMessage(WebhookEvent $event, Conversation $conversation, InboundEvent $content): bool
    {
        $button = $this->buttonOf($conversation, (string) $content->buttonPayload);
        $message = Message::query()->create([
            'tenant_id' => $event->tenant_id,
            'shop_id' => $event->shop_id,
            'conversation_id' => $conversation->id,
            'channel_id' => $event->channel_id,
            'role' => 'customer',
            'body' => $content->text,
            'attachments' => $content->attachments === [] ? null : $content->attachments,
            'sent_at_ms' => $content->sentAtMs,
            'channel_message_id' => $event->external_event_id,
            'metadata' => ['webhook_event_id' => (int) $event->id, 'kind' => $content->kind->value]
                + ($button === null ? [] : ['button' => $button->payload()]),
        ]);

        // Found by the server, with the AI or with a person.
        $this->claims->fromMessage($conversation, $message);
        $this->agreements->fromPress($conversation, $message);

        $sentAt = CarbonImmutable::createFromTimestampMsUTC($content->sentAtMs);
        $conversation->last_customer_message_at = max($sentAt, $conversation->last_customer_message_at?->toImmutable() ?? $sentAt);

        if ($conversation->handling_mode === HandlingMode::Human->value) {
            $conversation->fill(['inbox_status' => InboxStatus::WaitingMerchant->value])->save();
            ConversationAudit::write($conversation, 'ai.reply_blocked_human', ['message_id' => (int) $message->id]);

            return false;
        }

        // Agreeing to a total asks for no answer.
        if ($button instanceof TotalButton) {
            $conversation->save();

            return false;
        }

        $this->turns->mark($conversation);

        return true;
    }

    /** Only a website shows a button under a total; from anywhere else such a payload is no button. */
    private function buttonOf(Conversation $chat, string $payload): QuoteButton|CancelButton|TotalButton|null
    {
        return QuoteButton::fromPayload($payload) ?? CancelButton::fromPayload($payload)
            ?? ($chat->channel->belongsToMeta() ? null : TotalButton::fromPayload($payload));
    }

    /** @param  ?array<string, string>  $referral */
    public function keepAdReference(WebhookEvent $event, Conversation $conversation, ?array $referral): void
    {
        if ($referral !== null) {
            AdAttribution::query()->create([
                'tenant_id' => $event->tenant_id,
                'shop_id' => $event->shop_id,
                'conversation_id' => $conversation->id,
                'channel_type' => $event->event_source,
                'source' => $referral['source'] ?? null,
                'ad_id' => $referral['ad_id'] ?? null,
                'referral_payload' => $referral,
                'captured_at' => $event->received_at,
            ]);
        }
    }
}
