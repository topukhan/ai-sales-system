<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\ToolCall;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Models\ToolCallRecord;
use App\Domain\Ai\Services\ForbiddenTools;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;

/** The only way to run a tool that a model asked for: check, run, record. */
final class ToolRunner
{
    private const REFUSALS = ['tool_not_allowed', 'forbidden_argument', 'invalid_arguments', 'not_found', 'too_many_calls'];

    /** @param  bool  $isTooMany  The model asked for more at once than anybody needs. */
    public function run(ToolContext $context, AgentProfile $profile, ToolCall $call, bool $isTooMany = false): ToolResult
    {
        $started = hrtime(true);
        $tool = in_array($call->name, ForbiddenTools::NAMES, true) ? null : ($profile->tools[$call->name] ?? null);
        $result = $isTooMany ? ToolResult::refused('too_many_calls') : $this->result($context, $tool, $call);
        // A name the model made up could hold anything, for example a phone number.
        $name = isset($profile->tools[$call->name]) || in_array($call->name, ForbiddenTools::NAMES, true) ? $call->name : 'unknown';
        $this->record($context, $name, $result, intdiv(hrtime(true) - $started, 1_000_000));

        return $result;
    }

    private function result(ToolContext $context, ?Tool $tool, ToolCall $call): ToolResult
    {
        if ($tool === null) {
            return ToolResult::refused('tool_not_allowed');
        }
        if (ForbiddenTools::hasForbiddenArgument($call->arguments)) {
            return ToolResult::refused('forbidden_argument');
        }
        if (! $tool->rules()->accepts($call->arguments)) {
            return ToolResult::refused('invalid_arguments');
        }

        try {
            return $tool->run($context, $call->arguments);
        } catch (ProductSourceUnavailableException) {
            return ToolResult::refused('source_unavailable');
        }
    }

    private function record(ToolContext $context, string $tool, ToolResult $result, int $milliseconds): void
    {
        ToolCallRecord::query()->create([
            'tenant_id' => $context->tenantId,
            'shop_id' => $context->shopId,
            'conversation_id' => $context->conversationId,
            'turn_message_id' => $context->turnMessageId,
            'caller' => $context->caller->value,
            'tool' => $tool,
            'code' => $result->code,
            'product_ids' => $result->productIds === [] ? null : $result->productIds,
            'duration_ms' => $milliseconds,
        ]);
        if (in_array($result->code, self::REFUSALS, true)) {
            AuditLog::record(new AuditEntry(
                tenantId: $context->tenantId,
                event: 'ai.tool_denied',
                subjectType: $context->conversationId === null ? 'shop' : 'conversation',
                subjectId: $context->conversationId ?? $context->shopId,
                actorUserId: null,
                shopId: $context->shopId,
                metadata: ['tool' => $tool, 'reason' => $result->code],
            ));
        }
    }
}
