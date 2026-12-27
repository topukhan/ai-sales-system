<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Catalog\AuthoritativeCatalogQueryService;
use App\Domain\Ai\Services\AiToolAllowlistValidator;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;

final class AiToolExecutor
{
    public function __construct(
        private readonly AiToolAllowlistValidator $validator,
        private readonly AuthoritativeCatalogQueryService $catalogQuery,
    ) {}

    /**
     * Executes allowlisted tool calls strictly bound to server (tenantId, shopId, conversationId).
     * Never mutates order status, advance_paid, catalog price/stock, or policy.
     *
     * @param  list<array{name: string, arguments: array<string, mixed>}>  $toolCalls
     * @return array{handoff_requested: bool, handoff_reason: ?string, denied_count: int}
     */
    public function executeAll(int $tenantId, int $shopId, int $conversationId, array $toolCalls): array
    {
        $handoffRequested = false;
        $handoffReason = null;
        $deniedCount = 0;

        foreach ($toolCalls as $call) {
            $name = $call['name'];
            $args = $call['arguments'];
            $verdict = $this->validator->validate($name, $args);

            if (! $verdict['allowed']) {
                $deniedCount++;
                $this->audit($tenantId, $shopId, 'ai.tool_denied', $conversationId, [
                    'tool' => $name,
                    'reason' => $verdict['reason'],
                ]);

                continue;
            }

            if ($name === 'requestHumanHandoff') {
                $handoffRequested = true;
                $handoffReason = is_string($args['reason'] ?? null) ? trim($args['reason']) : 'ai_requested_handoff';

                continue;
            }

            if ($name === 'getProductDetails') {
                $productId = isset($args['product_id']) && is_numeric($args['product_id']) ? (int) $args['product_id'] : 0;
                $item = $productId > 0 ? $this->catalogQuery->getAuthoritativeProduct($tenantId, $shopId, $productId) : null;
                if ($item === null) {
                    $deniedCount++;
                    $this->audit($tenantId, $shopId, 'ai.tool_denied', $conversationId, [
                        'tool' => $name,
                        'reason' => 'product_not_in_shop_scope',
                    ]);
                }

                continue;
            }

            if ($name === 'submitPaymentProof') {
                $this->recordPaymentProof($tenantId, $shopId, $conversationId, $args);
            }
        }

        return [
            'handoff_requested' => $handoffRequested,
            'handoff_reason' => $handoffReason,
            'denied_count' => $deniedCount,
        ];
    }

    /** @param array<string, mixed> $args */
    private function recordPaymentProof(int $tenantId, int $shopId, int $conversationId, array $args): void
    {
        $orderId = isset($args['order_id']) && is_numeric($args['order_id']) ? (int) $args['order_id'] : 0;
        $order = Order::query()
            ->where('id', $orderId)
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('conversation_id', $conversationId)
            ->first();

        if ($order === null) {
            $this->audit($tenantId, $shopId, 'ai.tool_denied', $conversationId, [
                'tool' => 'submitPaymentProof',
                'reason' => 'order_not_in_conversation_scope',
            ]);

            return;
        }

        // P04: AI ONLY submits payment proof as 'submitted'; Order.status & advance_paid NEVER change here.
        $submission = OrderPaymentSubmission::query()->create([
            'tenant_id' => $tenantId,
            'shop_id' => $shopId,
            'order_id' => $order->id,
            'method' => is_string($args['method'] ?? null) ? substr(trim($args['method']), 0, 32) : 'bkash',
            'reference' => is_string($args['reference'] ?? null) ? substr(trim($args['reference']), 0, 191) : null,
            'status' => 'submitted',
            'submitted_amount' => isset($args['submitted_amount']) && is_numeric($args['submitted_amount']) && (float) $args['submitted_amount'] >= 0
                ? number_format((float) $args['submitted_amount'], 2, '.', '')
                : null,
        ]);

        $this->audit($tenantId, $shopId, 'ai.payment_claim_submitted', $conversationId, [
            'order_id' => (int) $order->id,
            'submission_id' => (int) $submission->id,
        ]);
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
