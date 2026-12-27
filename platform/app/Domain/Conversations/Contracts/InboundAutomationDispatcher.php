<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Contracts;

interface InboundAutomationDispatcher
{
    /**
     * Trigger automated AI reply pipeline for an inbound customer message.
     * Implementations MUST NOT run when Conversation handling_mode is 'human' or inbox_status is 'closed'.
     */
    public function dispatchForInboundMessage(int $tenantId, int $shopId, int $conversationId, int $messageId): void;
}
