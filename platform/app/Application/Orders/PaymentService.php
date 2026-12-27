<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use Illuminate\Support\Facades\DB;

final class PaymentService
{
    /**
     * P04: Records customer/AI payment claim as 'submitted' ONLY.
     * NEVER modifies Order.status or Order.advance_paid.
     *
     * @param  array<string, mixed>  $input
     */
    public function submitPaymentProof(
        int $tenantId,
        int $shopId,
        int $orderId,
        array $input,
        string $actorType = 'customer',
        ?int $actorUserId = null,
    ): OrderPaymentSubmission {
        return DB::transaction(function () use ($tenantId, $shopId, $orderId, $input, $actorType, $actorUserId): OrderPaymentSubmission {
            $order = Order::query()
                ->where('id', $orderId)
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->status === OrderStatus::Cancelled->value) {
                throw new OrderDomainException('Cannot submit payment proof for a cancelled order.', 422);
            }
            if ($order->payment_status === PaymentStatus::Verified->value) {
                throw new OrderDomainException('Order payment is already verified.', 422);
            }

            $method = is_string($input['method'] ?? null) && trim($input['method']) !== ''
                ? substr(strtolower(trim($input['method'])), 0, 32)
                : 'bkash';

            $submittedAmount = isset($input['submitted_amount']) && is_numeric($input['submitted_amount']) && (float) $input['submitted_amount'] >= 0
                ? number_format((float) $input['submitted_amount'], 2, '.', '')
                : null;

            $submission = OrderPaymentSubmission::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'order_id' => $order->id,
                'method' => $method,
                'reference' => is_string($input['reference'] ?? null) ? substr(trim($input['reference']), 0, 191) : null,
                'attachment_path' => is_string($input['attachment_path'] ?? null) ? substr(trim($input['attachment_path']), 0, 255) : null,
                'status' => 'submitted',
                'submitted_amount' => $submittedAmount,
            ]);

            if ($order->payment_status !== PaymentStatus::NotRequired->value) {
                $order->update(['payment_status' => PaymentStatus::ProofSubmitted->value]);
            }

            AuditLog::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'actor_type' => $actorType,
                'actor_id' => $actorUserId,
                'event' => 'payment.proof_submitted',
                'subject_type' => 'order',
                'subject_id' => $order->id,
                'metadata' => ['submission_id' => (int) $submission->id, 'method' => $method],
            ]);

            return $submission->fresh();
        });
    }

    /**
     * P04 / D2: Authorized Owner/Admin payment verification or rejection under lockForUpdate.
     */
    public function verifySubmission(
        int $tenantId,
        int $shopId,
        int $orderId,
        int $submissionId,
        string $decision,
        int $actorUserId,
        ?string $verifiedAmount = null,
        ?string $rejectionReason = null,
    ): Order {
        $normalized = strtolower(trim($decision));
        if (! in_array($normalized, ['verified', 'rejected'], true)) {
            throw new OrderDomainException('Decision must be verified or rejected.', 422);
        }

        return DB::transaction(function () use ($tenantId, $shopId, $orderId, $submissionId, $normalized, $actorUserId, $verifiedAmount, $rejectionReason): Order {
            $order = Order::query()
                ->where('id', $orderId)
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->lockForUpdate()
                ->firstOrFail();

            $submission = OrderPaymentSubmission::query()
                ->where('id', $submissionId)
                ->where('order_id', $order->id)
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->status === OrderStatus::Cancelled->value || $submission->status !== 'submitted') {
                AuditLog::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'actor_type' => 'user',
                    'actor_id' => $actorUserId,
                    'event' => 'order.transition_rejected',
                    'subject_type' => 'order',
                    'subject_id' => $order->id,
                    'metadata' => ['reason' => 'invalid_payment_verification_state', 'submission_id' => (int) $submission->id],
                ]);
                throw new OrderDomainException('Payment submission cannot be modified in its current state.', 422);
            }

            if ($normalized === 'rejected') {
                $reason = trim((string) ($rejectionReason ?? ''));
                if ($reason === '') {
                    throw new OrderDomainException('rejection_reason is required when rejecting payment.', 422);
                }

                $submission->update([
                    'status' => 'rejected',
                    'verified_by_user_id' => $actorUserId,
                    'verified_at' => now(),
                    'rejection_reason' => substr($reason, 0, 255),
                ]);

                if ($order->payment_status !== PaymentStatus::NotRequired->value) {
                    $order->update(['payment_status' => PaymentStatus::AwaitingPayment->value]);
                }

                AuditLog::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $shopId,
                    'actor_type' => 'user',
                    'actor_id' => $actorUserId,
                    'event' => 'payment.rejected',
                    'subject_type' => 'order',
                    'subject_id' => $order->id,
                    'metadata' => ['submission_id' => (int) $submission->id],
                ]);

                return $order->fresh(['items', 'paymentSubmissions']);
            }

            $rawAmount = $verifiedAmount
                ?? ($submission->submitted_amount !== null ? number_format((float) $submission->submitted_amount, 2, '.', '') : null)
                ?? number_format((float) $order->due_amount, 2, '.', '');

            if (bccomp($rawAmount, '0.00', 2) <= 0 || bccomp($rawAmount, number_format((float) $order->due_amount, 2, '.', ''), 2) > 0) {
                throw new OrderDomainException('Verified amount must be greater than zero and not exceed due_amount.', 422);
            }

            $newAdvance = bcadd(number_format((float) $order->advance_paid, 2, '.', ''), $rawAmount, 2);
            $newDue = bcsub(number_format((float) $order->grand_total, 2, '.', ''), $newAdvance, 2);
            if (bccomp($newDue, '0.00', 2) < 0) {
                $newDue = '0.00';
            }
            $codCollectible = in_array((string) $order->payment_method, ['cod', 'partial_advance'], true) ? $newDue : '0.00';

            $submission->update([
                'status' => 'verified',
                'verified_by_user_id' => $actorUserId,
                'verified_at' => now(),
            ]);

            $order->update([
                'advance_paid' => $newAdvance,
                'due_amount' => $newDue,
                'cod_collectible' => $codCollectible,
                'payment_status' => PaymentStatus::Verified->value,
            ]);

            AuditLog::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'actor_type' => 'user',
                'actor_id' => $actorUserId,
                'event' => 'payment.verified',
                'subject_type' => 'order',
                'subject_id' => $order->id,
                'metadata' => ['submission_id' => (int) $submission->id, 'verified_amount' => $rawAmount],
            ]);

            return $order->fresh(['items', 'paymentSubmissions']);
        });
    }
}
