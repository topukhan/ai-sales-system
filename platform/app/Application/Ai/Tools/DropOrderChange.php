<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Orders\ReplaceableOrders;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Conversations\Models\Conversation;

/** The customer does not want the change after all. */
final class DropOrderChange implements Tool
{
    public function __construct(private readonly TurnOrder $turn, private readonly ReplaceableOrders $orders) {}

    public function name(): string
    {
        return 'dropOrderChange';
    }

    public function description(): string
    {
        return 'When the customer no longer wants the change that startOrderChange began: the placed order stays as it is, '
            .'and the next order is a separate one.';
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
        return $this->turn->run($context, fn (Conversation $chat): ToolResult => $this->orders->drop($chat)
            ? ToolResult::ok('change_dropped')
            : ToolResult::refused('no_change'));
    }
}
