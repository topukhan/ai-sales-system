<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Audit\AuditedTransaction;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Orders\Services\OrderAmounts;
use App\Domain\Tenancy\Enums\AdvanceRule;

/**
 * Claims of payments, and what a person says about them. Only a checked claim counts, with the amount that person
 * entered; what was paid is always the sum of those. A payment never changes the status of the order.
 */
final class PaymentService
{
    public function __construct(
        private readonly AuditedTransaction $transaction,
        private readonly OrderAmounts $orderAmounts,
        private readonly OrderRefusals $refusals,
    ) {}

    /**
     * Records a claim only.
     *
     * @param  array<string, mixed>  $input
     */
    public function submitPaymentProof(int $tenantId, int $shopId, int $orderId, array $input, string $actorType = 'customer', ?int $actorUserId = null): OrderPaymentSubmission
    {
        return $this->transaction->run(function () use ($tenantId, $shopId, $orderId, $input, $actorType, $actorUserId): OrderPaymentSubmission {
            $order = $this->lockOrder($tenantId, $shopId, $orderId);
            if ($order->status === OrderStatus::Cancelled->value) {
                throw new OrderDomainException('Cannot submit payment proof for a cancelled order.', 422, new AuditEntry(
                    tenantId: $tenantId, event: 'order.transition_rejected', subjectType: 'order', subjectId: (int) $order->id,
                    actorUserId: $actorUserId, shopId: $shopId, metadata: ['reason' => 'payment_proof_on_cancelled'], actorType: $actorType,
                ));
            }
            $submission = OrderPaymentSubmission::query()->create($this->claim($input) + [
                'tenant_id' => $tenantId, 'shop_id' => $shopId, 'order_id' => $order->id, 'status' => 'submitted',
            ]);
            if ($order->payment_status !== PaymentStatus::NotRequired->value) {
                $order->update(['payment_status' => PaymentStatus::ProofSubmitted->value]);
            }
            $this->record($order, 'payment.proof_submitted', $actorUserId, ['submission_id' => (int) $submission->id, 'method' => $submission->method], $actorType);

            return $submission->fresh();
        });
    }

    /** @param  ?string  $amount  What really arrived; needed to verify. */
    public function verifySubmission(
        int $tenantId,
        int $shopId,
        int $orderId,
        int $submissionId,
        string $decision,
        int $actorUserId,
        ?string $amount = null,
        ?string $rejectionReason = null,
    ): Order {
        $decision = strtolower(trim($decision));
        $reason = trim((string) $rejectionReason);

        return $this->transaction->run(function () use ($tenantId, $shopId, $orderId, $submissionId, $decision, $actorUserId, $amount, $reason): Order {
            $order = $this->lockOrder($tenantId, $shopId, $orderId);
            $submission = OrderPaymentSubmission::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)
                ->where('order_id', $order->id)->whereKey($submissionId)->lockForUpdate()->firstOrFail();
            // After the look-ups, so an order of somebody else answers 404 whatever was sent.
            $check = $this->check($decision, $actorUserId, $amount, $reason);
            if (! $this->isRepeated($submission, $check)) {
                $this->decide($order, $submission, $check);
            }

            return $order->fresh(['items', 'paymentSubmissions']);
        });
    }

    /** @return array<string, mixed> The columns the decision writes. */
    private function check(string $decision, int $actorUserId, ?string $amount, string $reason): array
    {
        if ($decision === 'verified') {
            if ($amount === null || bccomp($amount, '0', 2) <= 0) {
                throw new OrderDomainException('Enter the amount that was received. It must be above zero.', 422);
            }

            return ['status' => $decision, 'verified_by_user_id' => $actorUserId, 'verified_amount' => bcadd($amount, '0', 2), 'rejection_reason' => null];
        }
        if ($decision !== 'rejected') {
            throw new OrderDomainException('Decision must be verified or rejected.', 422);
        }
        if ($reason === '') {
            throw new OrderDomainException('rejection_reason is required when rejecting payment.', 422);
        }

        return ['status' => $decision, 'verified_by_user_id' => $actorUserId, 'verified_amount' => null, 'rejection_reason' => mb_substr($reason, 0, 255)];
    }

    /** @param  array<string, mixed>  $check */
    private function isRepeated(OrderPaymentSubmission $submission, array $check): bool
    {
        foreach ($check as $column => $value) {
            if ((string) $submission->{$column} !== (string) $value) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $check */
    private function decide(Order $order, OrderPaymentSubmission $submission, array $check): void
    {
        if ($order->status === OrderStatus::Cancelled->value || $submission->status !== 'submitted') {
            $this->refuse($order, $submission, $check['verified_by_user_id']);
        }
        $submission->update($check + ['verified_at' => now()]);
        $paid = OrderAdvance::received($order);
        $order->update([
            'advance_paid' => $paid,
            ...$this->orderAmounts->balance($order->grand_total, $paid, $order->payment_method),
            'payment_status' => $this->paymentStatus($order, $paid)->value,
        ]);
        $verified = $check['verified_amount'] === null ? [] : ['verified_amount' => $check['verified_amount']];
        $this->record($order, "payment.{$check['status']}", $check['verified_by_user_id'], ['submission_id' => (int) $submission->id] + $verified);
    }

    private function refuse(Order $order, OrderPaymentSubmission $submission, int $actorUserId): never
    {
        $message = $submission->verified_by_user_id === null ? 'Payment submission cannot be modified in its current state.'
            : "{$this->refusals->nameOf($submission->verified_by_user_id)} {$submission->status} this payment at {$this->refusals->time($order, $submission->verified_at)}.";

        throw new OrderDomainException($message, 422, new AuditEntry(
            tenantId: (int) $order->tenant_id, event: 'order.transition_rejected', subjectType: 'order', subjectId: (int) $order->id,
            actorUserId: $actorUserId, shopId: (int) $order->shop_id,
            metadata: ['reason' => 'invalid_payment_verification_state', 'submission_id' => (int) $submission->id],
        ));
    }

    /** It follows from claims and payments, and stops nothing. */
    private function paymentStatus(Order $order, string $paid): PaymentStatus
    {
        $unchecked = OrderPaymentSubmission::query()->where('order_id', $order->id)->where('status', 'submitted')->exists();
        $waits = $order->payment_method === 'prepaid' || $order->advance_rule === AdvanceRule::Required->value;

        return match (true) {
            $unchecked && $order->payment_status !== PaymentStatus::NotRequired->value => PaymentStatus::ProofSubmitted,
            bccomp($paid, '0', 2) > 0 => PaymentStatus::Verified,
            $waits => PaymentStatus::AwaitingPayment,
            default => PaymentStatus::NotRequired,
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function claim(array $input): array
    {
        $text = static fn (string $key, int $length): ?string => is_string($input[$key] ?? null) ? mb_substr(trim($input[$key]), 0, $length) : null;
        $amount = $input['submitted_amount'] ?? null;

        return [
            'method' => strtolower($text('method', 32) ?: 'bkash'),
            'reference' => $text('reference', 191),
            'attachment_path' => $text('attachment_path', 255),
            'submitted_amount' => is_numeric($amount) && (float) $amount >= 0 ? number_format((float) $amount, 2, '.', '') : null,
        ];
    }

    private function lockOrder(int $tenantId, int $shopId, int $orderId): Order
    {
        return Order::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->whereKey($orderId)->lockForUpdate()->firstOrFail();
    }

    /** @param  array<string, mixed>  $metadata */
    private function record(Order $order, string $event, ?int $actorUserId, array $metadata, string $actorType = 'user'): void
    {
        AuditLog::record(new AuditEntry(
            tenantId: (int) $order->tenant_id, event: $event, subjectType: 'order', subjectId: (int) $order->id,
            actorUserId: $actorUserId, shopId: (int) $order->shop_id, metadata: $metadata, actorType: $actorType,
        ));
    }
}
