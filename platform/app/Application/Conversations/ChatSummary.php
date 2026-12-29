<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Collection;

/** The short form of a chat in the inbox: who it is, who takes care of it, whom it waits for, and why. */
final class ChatSummary
{
    /** What of() reads from a conversation. */
    public static function relations(): array
    {
        return [
            'channel:id,type,name,status,connection',
            'customer:id,display_name,normalized_phone',
            'channelIdentity:id,external_user_id',
            'assignee:id,name',
            'openQuestions:id,conversation_id',
            'orders' => static fn ($q) => $q->select('id', 'conversation_id')->where('status', OrderStatus::Pending->value),
            'handoffEpisodes' => static fn ($q) => $q->whereNull('resolved_at')->orderByDesc('id'),
        ];
    }

    /**
     * @param  Collection<int, Conversation>  $conversations  With relations() loaded.
     * @return list<array<string, mixed>>
     */
    public static function all(Collection $conversations): array
    {
        $episodes = $conversations->map(static fn (Conversation $chat): ?HandoffEpisode => $chat->handoffEpisodes->first())->filter();
        $apologies = $episodes->isEmpty() ? [] : Message::query()->with('delivery')->whereIn('conversation_id', $episodes->pluck('conversation_id'))
            ->whereIn('client_message_id', $episodes->map(static fn (HandoffEpisode $episode): string => $episode->messageKey(HandoffEpisode::APOLOGY)))
            ->get()->mapWithKeys(static fn (Message $message): array => [(int) $message->conversation_id => $message->delivery?->state])->all();

        return $conversations->map(static fn (Conversation $chat): array => self::of($chat, $apologies[$chat->id] ?? null))->values()->all();
    }

    /** @return array<string, mixed> */
    private static function of(Conversation $conversation, ?DeliveryState $apology): array
    {
        $episode = $conversation->handoffEpisodes->first();

        return [
            'id' => (int) $conversation->id,
            'shop_id' => (int) $conversation->shop_id,
            'channel_type' => (string) ($conversation->channel?->type ?? 'website'),
            'customer_label' => (string) ($conversation->customer?->display_name
                ?? $conversation->customer?->normalized_phone
                ?? $conversation->channelIdentity?->external_user_id
                ?? "Customer #{$conversation->id}"),
            'inbox_status' => (string) $conversation->inbox_status,
            'handling_mode' => (string) $conversation->handling_mode,
            'conversation_mode' => (string) $conversation->conversation_mode,
            'assigned_user_id' => $conversation->assigned_user_id !== null ? (int) $conversation->assigned_user_id : null,
            'assigned_to' => $conversation->assignee?->name,
            'waiting_reason' => $conversation->waiting_reason,
            'ai_outage_reason' => $conversation->ai_outage_reason,
            'open_questions' => $conversation->openQuestions->count(),
            'pending_orders' => $conversation->orders->count(),
            'can_retry' => self::canRetry($conversation),
            'handoff_reason' => $episode?->reason,
            'takeover_status' => self::takeoverStatus($conversation, $episode),
            'timeout_apology_status' => self::apologyStatus($episode, $apology),
            'last_customer_message_at' => $conversation->last_customer_message_at?->toIso8601String(),
            'updated_at' => $conversation->updated_at?->toIso8601String(),
        ];
    }

    /** The AI may have something to answer that it could not. */
    private static function canRetry(Conversation $conversation): bool
    {
        return $conversation->handling_mode === 'ai' && $conversation->inbox_status !== 'closed'
            && ($conversation->ai_outage_id !== null || in_array($conversation->waiting_reason, ['reply_failed', 'ai_key_missing'], true));
    }

    private static function takeoverStatus(Conversation $conversation, ?HandoffEpisode $episode): string
    {
        return match (true) {
            $conversation->inbox_status === 'closed' => 'closed',
            $conversation->handling_mode !== 'human' => 'ai_active',
            $episode?->first_human_reply_at !== null => 'human_replied',
            $conversation->assigned_user_id !== null => 'assigned_waiting',
            default => 'unassigned_waiting',
        };
    }

    private static function apologyStatus(?HandoffEpisode $episode, ?DeliveryState $apology): string
    {
        return match (true) {
            $episode?->apology_sent_at !== null => 'apology_sent',
            $episode?->first_human_reply_at !== null => 'human_replied',
            $episode?->timeout_at === null => 'disabled',
            $apology === DeliveryState::Unknown => 'apology_unclear',
            in_array($apology, [DeliveryState::Skipped, DeliveryState::FailedPermanent], true) => 'apology_not_sent',
            default => 'pending',
        };
    }
}
