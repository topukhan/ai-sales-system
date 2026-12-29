<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Orders\OrderAcceptance;
use App\Application\Orders\OrderQuotes;
use App\Application\Orders\ReplaceableOrders;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolCaller;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Ai\Words\ChangeWords;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\OrderQuote;

/** The model read a yes. OrderAcceptance decides whether it counts. */
final class AcceptQuote implements Tool
{
    public function __construct(
        private readonly TurnOrder $turn,
        private readonly TurnQuote $quote,
        private readonly OrderQuotes $quotes,
        private readonly OrderAcceptance $acceptance,
    ) {}

    public function name(): string
    {
        return 'acceptQuote';
    }

    public function description(): string
    {
        return 'Takes the order, only when the customer has now said yes to the summary that was sent. The server tells the customer.';
    }

    public function rules(): InputRules
    {
        return new InputRules([]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Commit;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        if ($context->caller !== ToolCaller::Ai || $context->conversationId === null) {
            return ToolResult::refused('use_the_order_form');
        }
        $chat = Conversation::query()->where('tenant_id', $context->tenantId)->where('shop_id', $context->shopId)->find($context->conversationId);
        $newest = $chat === null ? null : $this->quotes->newest($chat);
        if ($newest === null) {
            return ToolResult::refused('no_quote');
        }
        // Something more than a yes: the customer gets the quote again and can press the button.
        if ($newest->result !== OrderQuote::ACCEPTED && $this->saysMore($chat, (int) $context->turnMessageId)) {
            return $this->turn->run($context, fn (Conversation $locked): ToolResult => $this->quote->make($locked, (int) $context->turnMessageId));
        }

        return $this->accept($context, (int) $chat->answered_through_message_id);
    }

    private function accept(ToolContext $context, int $afterMessageId): ToolResult
    {
        $result = $this->acceptance->byMessage(
            $context->tenantId, $context->shopId, (int) $context->conversationId, $afterMessageId, (int) $context->turnMessageId, sends: false,
        );

        if ($result->refused !== null && ReplaceableOrders::isConflict($result->refused)) {
            return ToolResult::ok('handoff_requested', ['reason' => ReplaceableOrders::handoffReason($result->refused)]);
        }

        return match (true) {
            $result->order !== null => ToolResult::ok('order_received'),
            $result->quote !== null => ToolResult::ok('quote_will_be_sent', ['why' => $result->refused]),
            $result->refused === 'unavailable' => ToolResult::ok('cannot_be_ordered'),
            default => ToolResult::refused((string) $result->refused),
        };
    }

    /** Any message of the turn with a number, a question or a word such as "but". */
    private function saysMore(Conversation $chat, int $throughId): bool
    {
        return Message::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->where('role', 'customer')
            ->where('id', '>', (int) $chat->answered_through_message_id)->where('id', '<=', $throughId)->pluck('body')
            ->contains(static fn (?string $body): bool => ChangeWords::stopsYes((string) $body));
    }
}
