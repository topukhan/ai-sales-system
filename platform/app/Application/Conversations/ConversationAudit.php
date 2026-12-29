<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;

/** An audit row about something the application did in a chat by itself. */
final class ConversationAudit
{
    /** @param  array<string, mixed>  $metadata  Never the text of a message. */
    public static function write(Conversation $conversation, string $event, array $metadata = []): void
    {
        AuditLog::record(new AuditEntry(
            tenantId: (int) $conversation->tenant_id,
            event: $event,
            subjectType: 'conversation',
            subjectId: (int) $conversation->id,
            actorUserId: null,
            shopId: (int) $conversation->shop_id,
            metadata: $metadata,
        ));
    }
}
