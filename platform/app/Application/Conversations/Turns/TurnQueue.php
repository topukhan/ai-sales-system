<?php

declare(strict_types=1);

namespace App\Application\Conversations\Turns;

use App\Application\Conversations\Jobs\AnswerConversationJob;
use App\Application\Messaging\MessagingSettings;
use App\Application\Messaging\WorkFailed;
use App\Domain\Conversations\Models\Conversation;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "This chat needs a reply" is a mark on the conversation. The job only makes it happen soon; when the job is lost,
 * the scheduler finds the mark.
 */
final class TurnQueue
{
    /** How late the job may be before the scheduler looks after the turn. */
    private const GRACE_SECONDS = 60;

    public function __construct(private readonly MessagingSettings $settings) {}

    /** Every new customer message moves the reply back, but not further than the longest wait. Hold the lock. */
    public function mark(Conversation $conversation): void
    {
        $since = $conversation->needs_reply_since ?? now();
        $due = min(now()->addSeconds($this->settings->quietSeconds()), $since->copy()->addSeconds($this->settings->maxWaitSeconds()));

        $conversation->fill([
            'needs_reply_since' => $since,
            'reply_due_at' => max($due, now()),
            'turn_attempts' => 0,
            // While a reply is being prepared, its own end decides what happens next.
            'turn_next_check_at' => max($due->copy()->addSeconds(self::GRACE_SECONDS), $conversation->turn_claimed_until ?? $due),
        ])->save();
    }

    /** After the commit, so that the job finds the mark. */
    public function push(Conversation $conversation): void
    {
        try {
            AnswerConversationJob::dispatch((int) $conversation->id)->delay($conversation->reply_due_at);
        } catch (Throwable $e) {
            report(WorkFailed::during('Queueing a reply (the scheduler will do it)', $e));
        }
    }

    public function pushAfterCommit(Conversation $conversation): void
    {
        DB::afterCommit(fn () => $this->push($conversation));
    }

    /** @return array<string, null|int> The values of a chat without a turn. */
    public static function none(): array
    {
        return [
            'needs_reply_since' => null,
            'reply_due_at' => null,
            'turn_claim' => null,
            'turn_claimed_until' => null,
            'turn_attempts' => 0,
            'turn_next_check_at' => null,
        ];
    }
}
