<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Deliveries\Outbox;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;

/**
 * The two automatic messages of a handover. The database refuses a second one of the same kind for the same handover.
 * The caller holds the lock on the conversation.
 */
final class HandoffMessages
{
    public function __construct(private readonly Outbox $outbox) {}

    public function notice(Conversation $conversation, HandoffEpisode $episode): Message
    {
        return $this->write($conversation, $episode, 'handoff_ack', ServerTexts::HANDOFF_NOTICE);
    }

    public function apology(Conversation $conversation, HandoffEpisode $episode): Message
    {
        return $this->write($conversation, $episode, HandoffEpisode::APOLOGY, ServerTexts::HANDOFF_APOLOGY);
    }

    /** @param  ServerTexts::*  $text */
    private function write(Conversation $conversation, HandoffEpisode $episode, string $kind, string $text): Message
    {
        $language = ServerTexts::languageOf((int) $conversation->tenant_id, (int) $conversation->id);

        return $this->outbox->add($conversation, MessageOrigin::System, ServerTexts::get($text, $language), [
            'client_message_id' => $episode->messageKey($kind),
            'metadata' => ['kind' => $kind, 'episode_id' => $episode->episode_id],
        ]);
    }
}
