<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\Exceptions\AiGatewayUnavailableException;
use App\Domain\Ai\Services\PostOutputPolicyGuard;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Exceptions\ProductSourceUnavailableException;
use App\Domain\Conversations\Contracts\InboundAutomationDispatcher;
use App\Domain\Conversations\Contracts\OutboundReplySender;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SalesConversationOrchestrator implements InboundAutomationDispatcher
{
    public function __construct(
        private readonly TenantContextAssembler $contextAssembler,
        private readonly AiGatewayContract $aiGateway,
        private readonly AiToolExecutor $toolExecutor,
        private readonly PostOutputPolicyGuard $outputGuard,
        private readonly OutboundReplySender $replySender,
    ) {}

    public function dispatchForInboundMessage(int $tenantId, int $shopId, int $conversationId, int $messageId): void
    {
        $this->orchestrate($tenantId, $shopId, $conversationId, $messageId);
    }

    /** @return array{outcome: string, message_id: ?int} */
    public function orchestrate(int $tenantId, int $shopId, int $conversationId, int $triggerMessageId): array
    {
        $conversation = Conversation::query()
            ->where('id', $conversationId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->first();

        if ($conversation === null) {
            return ['outcome' => 'not_found', 'message_id' => null];
        }

        if ($conversation->inbox_status === InboxStatus::Closed->value) {
            $this->audit($tenantId, $shopId, 'ai.reply_blocked_closed', $conversationId, ['trigger_message_id' => $triggerMessageId]);

            return ['outcome' => 'blocked_closed', 'message_id' => null];
        }

        if ($conversation->handling_mode !== HandlingMode::Ai->value) {
            $this->audit($tenantId, $shopId, 'ai.reply_blocked_human', $conversationId, ['trigger_message_id' => $triggerMessageId]);

            return ['outcome' => 'blocked_human', 'message_id' => null];
        }

        $trigger = Message::query()
            ->where('id', $triggerMessageId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('conversation_id', $conversationId)
            ->first();

        if ($trigger === null) {
            return ['outcome' => 'trigger_not_found', 'message_id' => null];
        }

        $policy = ShopPolicy::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->first();

        // P01 deterministic refund-approval/dispute & missing-policy pre-checks BEFORE calling LLM.
        if ($this->isRefundApprovalOrDispute($trigger->body)) {
            $this->transitionToHuman($tenantId, $shopId, $conversationId, 'refund_ambiguous', 'ai.refund_ambiguous_handoff', $policy);

            return ['outcome' => 'handoff_refund_ambiguous', 'message_id' => null];
        }

        if ($this->isRefundInquiry($trigger->body) && ($policy === null || trim((string) $policy->refund_policy_text) === '')) {
            $this->transitionToHuman($tenantId, $shopId, $conversationId, 'policy_missing', 'ai.policy_missing_handoff', $policy);

            return ['outcome' => 'handoff_policy_missing', 'message_id' => null];
        }

        try {
            $assembled = $this->contextAssembler->assemble($tenantId, $shopId, $conversationId, (string) $trigger->body);
            // Execute external LLM call OUTSIDE DB locks (ADR 0007 §3.2).
            $response = $this->aiGateway->generate($assembled['request'], $assembled['credentials']);
        } catch (ProductSourceUnavailableException) {
            $this->transitionToHuman($tenantId, $shopId, $conversationId, 'catalog_source_unavailable', 'ai.unknown_fail_closed', $policy);

            return ['outcome' => 'fail_closed_catalog_unavailable', 'message_id' => null];
        } catch (AiGatewayUnavailableException $e) {
            $this->transitionToHuman($tenantId, $shopId, $conversationId, $e->errorCode, 'ai.unknown_fail_closed', $policy);

            return ['outcome' => 'fail_closed_ai_unavailable', 'message_id' => null];
        }

        $toolResult = $this->toolExecutor->executeAll($tenantId, $shopId, $conversationId, $response->toolCalls);

        if ($response->handoffRequested || $toolResult['handoff_requested']) {
            $reason = $response->handoffReason ?? $toolResult['handoff_reason'] ?? 'unknown_query';
            $this->transitionToHuman($tenantId, $shopId, $conversationId, $reason, 'handoff.triggered', $assembled['policy']);

            return ['outcome' => 'handoff_triggered', 'message_id' => null];
        }

        $replyText = trim((string) ($response->replyText ?? ''));
        $guard = $this->outputGuard->inspect($replyText);
        if (! $guard['allowed']) {
            $this->audit($tenantId, $shopId, 'ai.output_rejected_guard', $conversationId, [
                'violation' => $guard['violation'],
                'policy_version' => $assembled['request']->policyVersion,
            ]);
            $this->transitionToHuman($tenantId, $shopId, $conversationId, 'output_guard_rejected', 'handoff.triggered', $assembled['policy']);

            return ['outcome' => 'blocked_output_guard', 'message_id' => null];
        }

        return $this->commitReplyWithPreSendRecheck(
            $tenantId,
            $shopId,
            $conversationId,
            $triggerMessageId,
            $replyText,
            $assembled['request']->policyVersion,
        );
    }

    /** @return array{outcome: string, message_id: ?int} */
    private function commitReplyWithPreSendRecheck(
        int $tenantId,
        int $shopId,
        int $conversationId,
        int $triggerMessageId,
        string $replyText,
        int $policyVersion,
    ): array {
        return DB::transaction(function () use ($tenantId, $shopId, $conversationId, $triggerMessageId, $replyText, $policyVersion): array {
            $locked = Conversation::query()
                ->where('id', $conversationId)
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return ['outcome' => 'not_found', 'message_id' => null];
            }

            if ($locked->inbox_status === InboxStatus::Closed->value) {
                $this->audit($tenantId, $shopId, 'ai.reply_aborted_closed', $conversationId, ['trigger_message_id' => $triggerMessageId]);

                return ['outcome' => 'aborted_closed', 'message_id' => null];
            }

            $merchantRepliedInFlight = Message::query()
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->where('conversation_id', $conversationId)
                ->where('role', 'merchant')
                ->where('id', '>', $triggerMessageId)
                ->exists();

            if ($locked->handling_mode !== HandlingMode::Ai->value || $merchantRepliedInFlight) {
                $this->audit($tenantId, $shopId, 'ai.reply_aborted_human_takeover', $conversationId, ['trigger_message_id' => $triggerMessageId]);

                return ['outcome' => 'aborted_human_takeover', 'message_id' => null];
            }

            $message = Message::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'conversation_id' => $conversationId,
                'channel_id' => $locked->channel_id,
                'role' => 'assistant',
                'body' => $replyText,
                'delivery_status' => 'pending',
                'metadata' => ['policy_version' => $policyVersion, 'trigger_message_id' => $triggerMessageId],
            ]);

            $locked->loadMissing('channel');
            $deliveryStatus = $this->replySender->deliverManualReply($locked, $message);
            $message->update(['delivery_status' => $deliveryStatus]);

            $this->audit($tenantId, $shopId, 'ai.reply_sent', $conversationId, [
                'message_id' => (int) $message->id,
                'policy_version' => $policyVersion,
                'delivery_status' => $deliveryStatus,
            ]);

            return ['outcome' => 'sent', 'message_id' => (int) $message->id];
        });
    }

    private function transitionToHuman(int $tenantId, int $shopId, int $conversationId, string $reason, string $auditEvent, ?ShopPolicy $policy): void
    {
        DB::transaction(function () use ($tenantId, $shopId, $conversationId, $reason, $auditEvent, $policy): void {
            $locked = Conversation::query()
                ->where('id', $conversationId)
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->inbox_status === InboxStatus::Closed->value) {
                return;
            }

            $locked->update([
                'handling_mode' => HandlingMode::Human->value,
                'conversation_mode' => 'handoff',
                'inbox_status' => InboxStatus::WaitingMerchant->value,
            ]);

            $hasOpen = HandoffEpisode::query()
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->where('conversation_id', $conversationId)
                ->whereNull('resolved_at')
                ->exists();

            if (! $hasOpen) {
                $timeoutMin = $policy?->handoff_timeout_minutes;
                HandoffEpisode::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'conversation_id' => $conversationId,
                    'episode_id' => (string) Str::uuid(),
                    'reason' => substr($reason, 0, 128),
                    'triggered_by' => 'ai',
                    'started_at' => now(),
                    'timeout_at' => $timeoutMin !== null && $timeoutMin > 0 ? now()->addMinutes($timeoutMin) : null,
                ]);
            }

            $this->audit($tenantId, $shopId, $auditEvent, $conversationId, ['reason' => substr($reason, 0, 128)]);
        });
    }

    private function isRefundApprovalOrDispute(string $text): bool
    {
        return preg_match('/\b(approve\s+(my\s+)?refund|refund\s+my\s+money|give\s+me\s+(a\s+)?refund|want\s+(a\s+)?refund\s+now|money\s+back\s+now)\b/i', $text) === 1;
    }

    private function isRefundInquiry(string $text): bool
    {
        return preg_match('/\b(refund|return\s+policy|money\s+back|ferot)\b/i', $text) === 1;
    }

    /** @param array<string, mixed> $metadata */
    private function audit(int $tenantId, int $shopId, string $event, int $conversationId, array $metadata): void
    {
        AuditLog::query()->create([
            'tenant_id' => $tenantId,
            'shop_id' => $shopId,
            'actor_type' => 'system',
            'event' => $event,
            'subject_type' => 'conversation',
            'subject_id' => $conversationId,
            'metadata' => $metadata,
        ]);
    }
}
