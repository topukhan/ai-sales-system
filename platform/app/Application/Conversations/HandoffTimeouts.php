<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;

/** Nobody answered within the time limit of the shop: the customer gets one apology. The chat never goes back to the AI by itself. */
final class HandoffTimeouts
{
    public function __construct(private readonly ChatLock $chats, private readonly HandoffMessages $messages) {}

    /** The sweeper calls this once `next_check_at` is over, which starts as the end of the time limit. */
    public function apologise(int $episodeRowId): void
    {
        // The chat of a handover never changes, so it can be read before the locks.
        $conversationId = (int) HandoffEpisode::query()->whereKey($episodeRowId)->valueOrFail('conversation_id');

        $this->chats->run($conversationId, function (Conversation $conversation) use ($episodeRowId): void {
            $episode = HandoffEpisode::query()->whereKey($episodeRowId)->lockForUpdate()->firstOrFail();
            if (! $this->isDue($conversation, $episode)) {
                return;
            }

            $episode->update(['next_check_at' => null]);
            $delivery = $this->messages->apology($conversation, $episode)->delivery;
            // Saved is not sent. DeliveryResults writes down when it was.
            ConversationAudit::write($conversation, $delivery->state === DeliveryState::Skipped ? 'handoff.apology_skipped' : 'handoff.apology_saved', [
                'episode_id' => $episode->episode_id,
                'reason' => $delivery->reason,
            ]);
        });
    }

    private function isDue(Conversation $conversation, HandoffEpisode $episode): bool
    {
        return $episode->next_check_at !== null
            && $episode->needsApology()
            && $conversation->handling_mode === HandlingMode::Human->value
            && $conversation->inbox_status !== InboxStatus::Closed->value;
    }
}
