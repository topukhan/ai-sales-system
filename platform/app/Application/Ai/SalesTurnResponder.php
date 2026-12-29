<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Ai\Prompt\ChatHistory;
use App\Application\Ai\Prompt\SalesPrompt;
use App\Application\Ai\Prompt\ShopFacts;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\Enums\ToolCaller;
use App\Domain\Ai\Exceptions\AiFailedException;
use App\Domain\Ai\Services\PostOutputPolicyGuard;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Contracts\TurnResponder;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;
use App\Domain\Tenancy\Models\ShopPolicy;

/**
 * AUTO_REPLY=ai. Decides with the rules of the shop and the AI what the customer gets. ConversationTurns commits it.
 */
final class SalesTurnResponder implements TurnResponder
{
    public function __construct(
        private readonly AiConnections $connections,
        private readonly AssistantLoop $loop,
        private readonly ShopFacts $facts,
        private readonly ChatHistory $history,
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

        $credentials = $this->connections->for($turn->tenantId, $turn->shopId);
        if ($credentials === null) {
            return TurnResult::nothing('ai_key_missing');
        }

        try {
            return $this->ask($turn, $credentials);
        } catch (AiFailedException $e) {
            return TurnResult::handoff($e->reason->value, 'ai.unknown_fail_closed');
        }
    }

    private function ask(Turn $turn, AiCredentials $credentials): TurnResult
    {
        $profile = AgentProfile::sales();
        ['facts' => $facts, 'policy_version' => $policyVersion] = $this->facts->for($turn->tenantId, $turn->shopId);
        $context = new ToolContext($turn->tenantId, $turn->shopId, $turn->conversationId, ToolCaller::Ai, $turn->throughMessageId);
        $result = $this->loop->run($profile, $profile->prompt->system($facts), $this->history->for($turn), $credentials, $context);

        return $result->replyText === null ? $result : $this->guardedReply($turn, $result->replyText, $policyVersion);
    }

    private function guardedReply(Turn $turn, string $replyText, int $policyVersion): TurnResult
    {
        $guard = $this->outputGuard->inspect($replyText);
        if ($guard['allowed']) {
            return TurnResult::reply($replyText, ['policy_version' => $policyVersion, 'prompt_version' => SalesPrompt::VERSION]);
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
