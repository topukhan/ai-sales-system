<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Contracts;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;

interface OutboundReplySender
{
    /**
     * Decides whether the message may go out, for example within 24 hours of the customer's last one, and returns its
     * delivery status: 'pending' or 'skipped_window_expired'. 'sent' needs the confirmation of the channel.
     */
    public function deliverManualReply(Conversation $conversation, Message $message): string;
}
