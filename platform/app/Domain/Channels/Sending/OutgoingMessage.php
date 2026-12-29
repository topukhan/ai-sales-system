<?php

declare(strict_types=1);

namespace App\Domain\Channels\Sending;

use SensitiveParameter;

final readonly class OutgoingMessage
{
    /**
     * @param  string  $reference  Comes back in the echo of the channel and proves that it took this message.
     * @param  list<array{title: string, payload: string}>  $quickReplies  Buttons under the text. A press brings back its payload.
     */
    public function __construct(
        public string $pageId,
        #[SensitiveParameter]
        public string $accessToken,
        public string $recipientId,
        #[SensitiveParameter]
        public string $text,
        public string $reference,
        public array $quickReplies = [],
    ) {}
}
