<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

use App\Domain\Ai\Enums\ReplyTopic;

/** What the model came to in one turn: an answer, a handover, or nothing that may be used. */
final readonly class LoopAnswer
{
    /**
     * @param  list<string>  $questions  What it wants to ask the shop.
     * @param  bool  $isRefused  Its text was refused twice, or it never came to one.
     */
    private function __construct(
        public ?ReplyTopic $topic = null,
        public ?string $text = null,
        public ?string $handoffReason = null,
        public array $questions = [],
        public bool $isRefused = false,
    ) {}

    /** @param  list<string>  $questions */
    public static function reply(ReplyTopic $topic, string $text, array $questions): self
    {
        return new self(topic: $topic, text: $text, questions: $questions);
    }

    public static function handoff(string $reason): self
    {
        return new self(handoffReason: $reason);
    }

    /** @param  list<string>  $questions */
    public static function refused(array $questions): self
    {
        return new self(questions: $questions, isRefused: true);
    }
}
