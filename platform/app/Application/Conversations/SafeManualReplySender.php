<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Contracts\OutboundReplySender;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;

final class SafeManualReplySender implements OutboundReplySender
{
    public function deliverManualReply(Conversation $conversation, Message $message): string
    {
        $channelType = (string) ($conversation->channel?->type ?? 'website');

        if (in_array($channelType, ['messenger', 'whatsapp'], true)) {
            $lastInbound = $conversation->last_customer_message_at;
            if ($lastInbound !== null && $lastInbound->lt(now()->subHours(24))) {
                AuditLog::query()->create([
                    'tenant_id' => $conversation->tenant_id,
                    'shop_id' => $conversation->shop_id,
                    'actor_type' => 'system',
                    'event' => 'conversation.reply_skipped_window',
                    'subject_type' => 'conversation',
                    'subject_id' => $conversation->id,
                    'metadata' => ['message_id' => $message->id, 'channel_type' => $channelType],
                ]);

                return 'skipped_window_expired';
            }
        }

        // Nothing sends it yet, and nobody may read here that it was sent.
        return 'pending';
    }
}
