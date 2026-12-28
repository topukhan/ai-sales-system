<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Conversations\Turns\TurnQueue;
use App\Application\Deliveries\Outbox;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Support\Str;

/** Gives a chat to a person, whoever asked for it. The caller holds the lock on the conversation. */
final class HandoffOpener
{
    public function __construct(private readonly Outbox $outbox) {}

    public function open(Conversation $conversation, string $reason, string $triggeredBy): void
    {
        $conversation->update([
            ...TurnQueue::none(),
            'handling_mode' => HandlingMode::Human->value,
            'conversation_mode' => 'handoff',
            'inbox_status' => InboxStatus::WaitingMerchant->value,
            'waiting_reason' => null,
        ]);

        $this->outbox->skipOutdated($conversation);

        $chat = ['tenant_id' => $conversation->tenant_id, 'shop_id' => $conversation->shop_id];
        if (HandoffEpisode::query()->where($chat)->where('conversation_id', $conversation->id)->whereNull('resolved_at')->exists()) {
            return;
        }

        $timeoutMinutes = (int) ShopPolicy::query()->where($chat)->value('handoff_timeout_minutes');
        HandoffEpisode::query()->create([
            ...$chat,
            'conversation_id' => $conversation->id,
            'episode_id' => (string) Str::uuid(),
            'reason' => $reason,
            'triggered_by' => $triggeredBy,
            'started_at' => now(),
            'timeout_at' => $timeoutMinutes > 0 ? now()->addMinutes($timeoutMinutes) : null,
        ]);
    }
}
