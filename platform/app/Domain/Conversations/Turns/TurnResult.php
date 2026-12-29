<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Turns;

use App\Domain\Ai\Enums\AiFailure;

/**
 * Exactly one of: an answer for the customer (a text, questions for the shop, or both), a reason to hand over to a
 * person, a failure of the AI, or nothing.
 */
final readonly class TurnResult
{
    /**
     * @param  array<string, mixed>  $metadata
     * @param  list<string>  $questions  For the shop. Saved together with the reply.
     * @param  bool  $announce  The server adds that the shop will answer.
     * @param  bool  $byAi  The AI answered, so an outage is over.
     */
    private function __construct(
        public ?string $replyText = null,
        public ?string $handoffReason = null,
        public string $handoffEvent = 'handoff.triggered',
        public array $metadata = [],
        public string $waitingReason = 'auto_reply_off',
        public array $questions = [],
        public bool $announce = true,
        public bool $byAi = false,
        public ?AiFailure $failure = null,
    ) {}

    /** @param  array<string, mixed>  $metadata  Stored with the reply. */
    public static function reply(string $text, array $metadata = []): self
    {
        return new self(replyText: $text, metadata: $metadata);
    }

    /**
     * What a turn of the AI came to.
     *
     * @param  array<string, mixed>  $metadata
     * @param  list<string>  $questions
     */
    public static function answered(?string $text, array $metadata, array $questions = [], bool $announce = true): self
    {
        return new self(replyText: $text, metadata: $metadata, questions: $questions, announce: $announce, byAi: true);
    }

    /** @param  string  $auditEvent  How the audit log names it. */
    public static function handoff(string $reason, string $auditEvent = 'handoff.triggered'): self
    {
        return new self(handoffReason: mb_substr($reason, 0, 128), handoffEvent: $auditEvent);
    }

    /** Nobody answers automatically. The chat waits for a person, but the AI is not switched off for it. */
    public static function nothing(string $reason = 'auto_reply_off'): self
    {
        return new self(waitingReason: $reason);
    }

    /** The AI could not be asked, or gave nothing usable. Another attempt may work. */
    public static function failed(AiFailure $failure): self
    {
        return new self(failure: $failure);
    }

    /** An answer with a text of the server in front of it. A handover stays as it is. */
    public function after(string $text): self
    {
        return $this->replyText === null ? $this : new self(
            replyText: "{$text}\n\n{$this->replyText}", metadata: $this->metadata, questions: $this->questions,
            announce: $this->announce, byAi: $this->byAi,
        );
    }

    public function isAnswer(): bool
    {
        return $this->replyText !== null || $this->questions !== [];
    }
}
