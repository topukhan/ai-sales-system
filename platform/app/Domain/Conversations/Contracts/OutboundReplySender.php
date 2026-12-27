<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Contracts;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;

interface OutboundReplySender
{
    /**
     * Evaluates channel delivery eligibility (including 24h window guard) and dispatches/records delivery.
     * Returns resulting delivery_status ('sent', 'queued', or 'skipped_window_expired').
     */
    public function deliverManualReply(Conversation $conversation, Message $message): string;
}
