<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Conversations\ChatLock;
use App\Application\Conversations\MerchantQuestions;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolCaller;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;

final class AskMerchant implements Tool
{
    public function __construct(private readonly ChatLock $chats, private readonly MerchantQuestions $questions) {}

    public function name(): string
    {
        return 'askMerchant';
    }

    public function description(): string
    {
        return 'Passes a question you cannot answer to the shop. The chat stays with you: answer the rest now and do not guess.';
    }

    public function rules(): InputRules
    {
        return new InputRules(['question' => ['type' => 'text', 'description' => 'The question of the customer, short and complete.']]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Commit;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        // In a turn of the AI the question is saved with the reply, after the check that nothing happened meanwhile.
        if ($context->caller === ToolCaller::Ai) {
            return ToolResult::ok('question_noted');
        }
        $isHere = $context->conversationId !== null && Conversation::query()->whereKey($context->conversationId)
            ->where('tenant_id', $context->tenantId)->where('shop_id', $context->shopId)->exists();

        return $isHere ? $this->chats->run($context->conversationId, fn (Conversation $chat): ToolResult => $this->save($chat, $arguments['question']))
            : ToolResult::refused('not_found');
    }

    private function save(Conversation $chat, string $question): ToolResult
    {
        if ($chat->inbox_status === InboxStatus::Closed->value) {
            return ToolResult::refused('chat_closed');
        }
        $messageId = (int) Message::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('role', 'customer')->max('id');
        if ($messageId === 0) {
            return ToolResult::refused('not_found');
        }

        return ToolResult::ok($this->questions->save($chat, $messageId, [$question]) === [] ? 'already_open' : 'question_saved');
    }
}
