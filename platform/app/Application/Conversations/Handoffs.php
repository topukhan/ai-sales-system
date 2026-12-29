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

/** A chat goes to a person, gets its first answer, and is done. The caller holds the lock on the conversation. */
final class Handoffs
{
    public const BY_AI = 'ai';

    public const BY_MEMBER = 'merchant';

    public function __construct(
        private readonly Outbox $outbox,
        private readonly HandoffMessages $messages,
        private readonly MerchantQuestions $questions,
    ) {}

    public function open(Conversation $conversation, string $reason, string $triggeredBy): void
    {
        $conversation->update([
            ...TurnQueue::none(),
            ...AiOutage::none(),
            'handling_mode' => HandlingMode::Human->value,
            'conversation_mode' => 'handoff',
            'inbox_status' => InboxStatus::WaitingMerchant->value,
            'waiting_reason' => null,
        ]);

        $this->questions->interrupt($conversation, 'human_takeover');
        $this->outbox->skipOutdated($conversation);
        if (HandoffEpisode::openOf($conversation)->exists()) {
            return;
        }

        $chat = ['tenant_id' => $conversation->tenant_id, 'shop_id' => $conversation->shop_id];
        $limit = (int) ShopPolicy::query()->where($chat)->value('handoff_timeout_minutes');
        $timeoutAt = $limit > 0 ? now()->addMinutes($limit) : null;
        $episode = HandoffEpisode::query()->create([
            ...$chat,
            'conversation_id' => $conversation->id,
            'episode_id' => (string) Str::uuid(),
            'reason' => $reason,
            'triggered_by' => $triggeredBy,
            'started_at' => now(),
            'timeout_at' => $timeoutAt,
            'next_check_at' => $timeoutAt,
        ]);
        if ($triggeredBy === self::BY_AI) {
            // A person who takes over is about to write, and needs no announcement.
            $this->messages->notice($conversation, $episode);
        }
    }

    /** A person wrote to the customer. An apology that still waits is not needed any more. */
    public function answered(Conversation $conversation): void
    {
        HandoffEpisode::openOf($conversation)->whereNull('first_human_reply_at')->update(['first_human_reply_at' => now()]);
        $this->outbox->skipOutdated($conversation);
    }

    /** The chat goes back to the AI or is closed. Update the conversation first. */
    public function resolve(Conversation $conversation): void
    {
        HandoffEpisode::openOf($conversation)->update(['resolved_at' => now()]);
        $this->outbox->skipOutdated($conversation);
    }
}
