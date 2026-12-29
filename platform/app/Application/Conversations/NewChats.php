<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Ai\AiConnections;
use App\Application\Messaging\AutoReply;
use App\Application\Messaging\MessagingSettings;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\ChannelIdentity;

/** A chat starts with the AI, or with a person when the AI should answer and the shop has none. */
final class NewChats
{
    public function __construct(private readonly MessagingSettings $settings, private readonly AiConnections $connections) {}

    /** Hold the lock on the identity. */
    public function startFor(ChannelIdentity $customer): Conversation
    {
        $chat = Conversation::startFor($customer);
        $hasNoAi = $this->settings->autoReply() === AutoReply::Ai
            && $this->connections->for((int) $chat->tenant_id, (int) $chat->shop_id) === null;
        if ($hasNoAi) {
            // Not a handover: no notice is written and no apology timer runs.
            $chat->update([
                'handling_mode' => HandlingMode::Human->value,
                'conversation_mode' => 'handoff',
                'inbox_status' => InboxStatus::WaitingMerchant->value,
                'waiting_reason' => 'ai_key_missing',
            ]);
            ConversationAudit::write($chat, 'conversation.waiting_for_person', ['reason' => 'ai_key_missing']);
        }

        return $chat;
    }
}
