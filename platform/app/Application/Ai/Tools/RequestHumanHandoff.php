<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Conversations\ChatLock;
use App\Application\Conversations\ConversationAudit;
use App\Application\Conversations\Handoffs;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolCaller;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;

final class RequestHumanHandoff implements Tool
{
    /** Fixed, so that no text of the model or the customer becomes the stored reason. */
    private const REASONS = ['asked_for_person', 'complaint', 'refund', 'wants_to_order', 'unknown_question'];

    public function __construct(private readonly ChatLock $chats, private readonly Handoffs $handoffs) {}

    public function name(): string
    {
        return 'requestHumanHandoff';
    }

    public function description(): string
    {
        return 'Hands the whole chat to a person of the shop. You will not answer any more.';
    }

    public function rules(): InputRules
    {
        return new InputRules(['reason' => ['type' => 'text', 'options' => self::REASONS, 'description' => 'Why a person is needed.']]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Commit;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        $data = ['reason' => $arguments['reason']];
        // In a turn of the AI the handover is saved by the turn itself, which first checks under the lock that
        // nothing happened meanwhile (ADR 0010 §1.4).
        if ($context->caller === ToolCaller::Ai) {
            return ToolResult::ok('handoff_requested', $data);
        }
        $isHere = $context->conversationId !== null && Conversation::query()->whereKey($context->conversationId)
            ->where('tenant_id', $context->tenantId)->where('shop_id', $context->shopId)->exists();

        return $isHere ? $this->chats->run($context->conversationId, fn (Conversation $chat): ToolResult => $this->handOver($chat, $data))
            : ToolResult::refused('not_found');
    }

    /** @param  array<string, mixed>  $data */
    private function handOver(Conversation $chat, array $data): ToolResult
    {
        if ($chat->inbox_status === InboxStatus::Closed->value) {
            return ToolResult::refused('chat_closed');
        }
        if ($chat->handling_mode === HandlingMode::Human->value) {
            return ToolResult::ok('already_with_person', $data);
        }
        $this->handoffs->open($chat, $data['reason'], Handoffs::BY_MEMBER);
        ConversationAudit::write($chat, 'handoff.triggered', $data);

        return ToolResult::ok('handed_over', $data);
    }
}
