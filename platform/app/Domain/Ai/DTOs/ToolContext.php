<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

use App\Domain\Ai\Enums\ToolCaller;

/** Where and for whom a tool runs. The server fills it in; the model cannot change any of it. */
final readonly class ToolContext
{
    /** @param  ?int  $turnMessageId  The newest customer message of the turn, when the AI calls. */
    public function __construct(
        public int $tenantId,
        public int $shopId,
        public ?int $conversationId,
        public ToolCaller $caller,
        public ?int $turnMessageId = null,
    ) {}
}
