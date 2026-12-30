<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Application\Conversations\Turns\TurnQueue;
use App\Application\Deliveries\Outbox;
use App\Application\Messaging\MessagingSettings;
use App\Domain\Ai\Enums\AiFailure;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\WaitingReason;
use Illuminate\Support\Str;

/**
 * The AI could not answer a chat. The customer is told once for each outage, the chat says why, and it stays with the
 * AI. A turn that succeeds ends the outage. The caller holds the lock on the conversation.
 */
final class AiOutage
{
    /** What the message is called: in metadata.kind and at the start of its client_message_id. */
    public const NOTICE = 'ai_outage';

    /** A first failure may be gone with the next attempt. */
    private const FAILURES_BEFORE_NOTICE = 2;

    public function __construct(private readonly Outbox $outbox, private readonly MessagingSettings $settings) {}

    /** @return array<string, null|int> The values of a chat without an outage. */
    public static function none(): array
    {
        return ['ai_outage_id' => null, 'ai_outage_reason' => null, 'ai_outage_since' => null, 'ai_outage_failures' => 0];
    }

    /** A turn failed. Its customer messages stay unanswered. */
    public function failed(Conversation $chat, AiFailure $reason): string
    {
        $failures = $chat->ai_outage_failures + 1;
        $chat->update([
            'ai_outage_id' => $chat->ai_outage_id ?? (string) Str::uuid(),
            'ai_outage_since' => $chat->ai_outage_since ?? now(),
            'ai_outage_reason' => $reason->value,
            'ai_outage_failures' => min($failures, 1000),
        ]);
        $isOver = $reason->isPermanent() || $chat->turn_attempts >= $this->settings->maxAttempts();
        ConversationAudit::write($chat, 'ai.unknown_fail_closed', ['reason' => $reason->value, 'attempt' => (int) $chat->turn_attempts]);

        $chat->update($isOver ? TurnQueue::none() : [
            'turn_claim' => null,
            'turn_claimed_until' => null,
            'turn_next_check_at' => now()->addSeconds($this->settings->retryDelaySeconds(max(1, $chat->turn_attempts))),
        ]);
        if ($isOver || $failures >= self::FAILURES_BEFORE_NOTICE) {
            $chat->update(WaitingReason::columns($chat, InboxStatus::WaitingMerchant, $reason->value));
            $this->tellCustomer($chat);
        }

        return "failed_{$reason->value}";
    }

    private function tellCustomer(Conversation $chat): void
    {
        $key = self::NOTICE.":{$chat->id}:{$chat->ai_outage_id}";
        if (Message::query()->where('conversation_id', $chat->id)->where('client_message_id', $key)->exists()) {
            return;
        }
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        $this->outbox->add($chat, MessageOrigin::System, ServerTexts::get(ServerTexts::OUTAGE, $language), [
            'client_message_id' => $key,
            'metadata' => ['kind' => self::NOTICE, 'outage_id' => $chat->ai_outage_id],
        ]);
    }
}
