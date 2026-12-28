<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Turns;

/** What one automatic reply has to answer: every customer message since the last answer, in the order of the chat. */
final readonly class Turn
{
    /**
     * @param  int  $afterMessageId  The last message that was answered before.
     * @param  int  $throughMessageId  The newest message in it. A later one makes the reply out of date.
     * @param  list<string>  $customerMessages  Text to read, attachments as their type, for example "[image]".
     */
    public function __construct(
        public int $tenantId,
        public int $shopId,
        public int $conversationId,
        public int $afterMessageId,
        public int $throughMessageId,
        public array $customerMessages,
    ) {}

    public function text(): string
    {
        return implode("\n", $this->customerMessages);
    }
}
