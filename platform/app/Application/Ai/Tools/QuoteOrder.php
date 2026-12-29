<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Conversations\Models\Conversation;

final class QuoteOrder implements Tool
{
    public function __construct(private readonly TurnOrder $turn, private readonly TurnQuote $quote) {}

    public function name(): string
    {
        return 'quoteOrder';
    }

    public function description(): string
    {
        return 'Has the summary of the order with all amounts sent to the customer, who is asked to say yes to it.';
    }

    public function rules(): InputRules
    {
        return new InputRules([]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Draft;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        return $this->turn->run($context, fn (Conversation $chat): ToolResult => $this->quote->make($chat, (int) $context->turnMessageId));
    }
}
