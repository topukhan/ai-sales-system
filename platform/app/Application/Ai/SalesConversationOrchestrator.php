<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\Exceptions\AiGatewayUnavailableException;
use App\Domain\Ai\Services\PostOutputPolicyGuard;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Conversations\Contracts\TurnResponder;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;
use App\Domain\Tenancy\Models\ShopPolicy;

/**
 * AUTO_REPLY=ai. Decides with the rules of the shop and the AI what the customer gets. ConversationTurns commits it.
 */
final class SalesConversationOrchestrator implements TurnResponder
{
    public function __construct(
        private readonly TenantContextAssembler $contextAssembler,
        private readonly AiGatewayContract $aiGateway,
        private readonly AiToolExecutor $toolExecutor,
        private readonly PostOutputPolicyGuard $outputGuard,
    ) {}

    public function respond(Turn $turn): TurnResult
    {
        // P01 deterministic refund-approval/dispute & missing-policy pre-checks BEFORE calling LLM.
        if ($this->isRefundApprovalOrDispute($turn->text())) {
            return TurnResult::handoff('refund_ambiguous', 'ai.refund_ambiguous_handoff');
        }
        if ($this->isRefundInquiry($turn->text()) && ! $this->hasRefundPolicy($turn)) {
            return TurnResult::handoff('policy_missing', 'ai.policy_missing_handoff');
        }

        try {
            $assembled = $this->contextAssembler->assemble($turn->tenantId, $turn->shopId, $turn->conversationId, $turn->text());
            $response = $this->aiGateway->generate($assembled['request'], $assembled['credentials']);
        } catch (ProductSourceUnavailableException) {
            return TurnResult::handoff('catalog_source_unavailable', 'ai.unknown_fail_closed');
        } catch (AiGatewayUnavailableException $e) {
            return TurnResult::handoff($e->errorCode, 'ai.unknown_fail_closed');
        }

        $toolResult = $this->toolExecutor->executeAll($turn->tenantId, $turn->shopId, $turn->conversationId, $response->toolCalls);
        if ($response->handoffRequested || $toolResult['handoff_requested']) {
            return TurnResult::handoff($response->handoffReason ?? $toolResult['handoff_reason'] ?? 'unknown_query');
        }

        return $this->guardedReply($turn, trim((string) ($response->replyText ?? '')), $assembled['request']->policyVersion);
    }

    private function guardedReply(Turn $turn, string $replyText, int $policyVersion): TurnResult
    {
        $guard = $this->outputGuard->inspect($replyText);
        if ($guard['allowed']) {
            return TurnResult::reply($replyText, ['policy_version' => $policyVersion]);
        }

        AuditLog::record(new AuditEntry(
            tenantId: $turn->tenantId,
            event: 'ai.output_rejected_guard',
            subjectType: 'conversation',
            subjectId: $turn->conversationId,
            actorUserId: null,
            shopId: $turn->shopId,
            metadata: ['violation' => $guard['violation'], 'policy_version' => $policyVersion],
        ));

        return TurnResult::handoff('output_guard_rejected');
    }

    private function hasRefundPolicy(Turn $turn): bool
    {
        $text = ShopPolicy::query()->where('tenant_id', $turn->tenantId)->where('shop_id', $turn->shopId)->value('refund_policy_text');

        return trim((string) $text) !== '';
    }

    private function isRefundApprovalOrDispute(string $text): bool
    {
        return preg_match('/\b(approve\s+(my\s+)?refund|refund\s+my\s+money|give\s+me\s+(a\s+)?refund|want\s+(a\s+)?refund\s+now|money\s+back\s+now)\b/i', $text) === 1;
    }

    private function isRefundInquiry(string $text): bool
    {
        return preg_match('/\b(refund|return\s+policy|money\s+back|ferot)\b/i', $text) === 1;
    }
}
