<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Deliveries\DeliveryCheck;
use App\Application\Deliveries\DeliveryText;
use App\Application\Setup\ShopActor;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Context\TenantContext;

/**
 * A member approves a pending order. It needs the customer's yes, every amount, and a total the customer was sent, told
 * or agreed to. Payment is not needed; what had arrived is kept. The yes is never written here.
 */
final class OrderApproval
{
    public function __construct(
        private readonly LockedOrder $locked,
        private readonly OrderRefusals $refusals,
        private readonly OrderMessages $messages,
        private readonly DeliveryCheck $check,
        private readonly ReplaceableOrders $replaceable,
        private readonly TotalAgreement $agreement,
    ) {}

    /** @param  ?string  $toldNote  How the customer was told the total or agreed to it, when no message proves it. */
    public function approve(ShopActor $actor, int $orderId, int $version, ?string $note = null, ?string $toldNote = null): Order
    {
        return $this->locked->run($actor, $orderId, function (Order $order, Conversation $chat, TenantContext $context) use ($actor, $version, $note, $toldNote): Order {
            if ($this->isRepeated($order, $actor, $version)) {
                return $order->load(['items', 'paymentSubmissions']);
            }
            $this->refuseWhatCannotBeApproved($order, $actor, $version);
            $told = $this->toldTotal($order, $chat, $context, $actor, trim((string) $toldNote));
            $asked = OrderAdvance::asked($order);
            $received = OrderAdvance::received($order);
            $order->update($told + [
                'status' => OrderStatus::Confirmed->value, 'version' => $order->version + 1,
                'approved_by_user_id' => $actor->userId, 'approved_at' => now(), 'approval_note' => $note,
                'advance_amount' => $asked,
                'advance_at_approval' => OrderAdvance::state($asked, $received), 'advance_received_at_approval' => $received,
            ]);
            $this->replaceable->unload($chat, (int) $order->id);
            $this->record($order, $actor);
            $this->messages->approved($chat, $order, $actor);

            return $order->fresh(['items', 'paymentSubmissions']);
        });
    }

    /** The same member with the same request again, as a double click sends it. */
    private function isRepeated(Order $order, ShopActor $actor, int $version): bool
    {
        return $order->status === OrderStatus::Confirmed->value
            && (int) $order->approved_by_user_id === $actor->userId && $version === $order->version - 1;
    }

    private function refuseWhatCannotBeApproved(Order $order, ShopActor $actor, int $version): void
    {
        if ($order->status === OrderStatus::Cancelled->value) {
            $this->refusals->reject($order, $actor, 'invalid_confirm_state', $this->refusals->cancelled($order).' It was not approved.');
        }
        if ($order->status === OrderStatus::Confirmed->value) {
            $this->refusals->reject($order, $actor, 'invalid_confirm_state', $this->refusals->approved($order).' It was not approved again.');
        }
        $this->refusals->requireVersion($order, $actor, $version, 'It was not approved.');
        if ($order->customer_yes_source === null) {
            $this->refusals->reject($order, $actor, 'no_customer_yes', 'There is no record that the customer agreed, so this order cannot be confirmed.');
        }
        if ($order->grand_total === null) {
            $this->refusals->reject($order, $actor, 'amounts_not_set', 'The total of this order is not set, so it cannot be confirmed.');
        }
    }

    /**
     * A total that was filled in after the order must have reached the customer. Only when Messenger takes no message
     * any more, an Owner or Admin may tell it by phone. In a website chat a saved message is not seen by that, so the
     * customer presses Confirm under it, or else an Owner or Admin writes that the customer agreed.
     *
     * @return array<string, mixed> Who told it, when and the note; empty when the message is the proof.
     */
    private function toldTotal(Order $order, Conversation $chat, TenantContext $context, ShopActor $actor, string $note): array
    {
        if ($order->charges_set_by_user_id === null || $this->agreement->isGiven($order)) {
            return [];
        }
        $isSentByMeta = $chat->channel->belongsToMeta();
        $delivery = $isSentByMeta ? MessageDelivery::query()->where('message_id', $order->total_message_id)->first() : null;
        if ($delivery?->state->isSent() === true) {
            return [];
        }
        if ($note === '') {
            $this->refusals->reject($order, $actor, 'total_not_sent', $isSentByMeta
                ? 'The customer has not got the total yet. '.($delivery === null ? 'Not sent' : DeliveryText::of($delivery, $delivery->channel)['label'])
                : 'The customer has not confirmed the total. Write down that the customer agreed to it.');
        }
        if (! $context->isOwnerOrAdmin()) {
            $this->refusals->reject($order, $actor, 'total_told_needs_admin', 'Only an Owner or Admin can approve with a total agreed outside the chat.', 403);
        }
        if ($isSentByMeta && $this->check->channelRefusalFor($chat, $chat->channel) !== 'window_closed') {
            $this->refusals->reject($order, $actor, 'total_can_be_sent', 'A message can still be sent to this customer, so send the total.');
        }

        return ['total_told_by_user_id' => $actor->userId, 'total_told_at' => now(), 'total_told_note' => $note];
    }

    private function record(Order $order, ShopActor $actor): void
    {
        AuditLog::record(new AuditEntry(
            tenantId: (int) $order->tenant_id, event: 'order.confirmed', subjectType: 'order', subjectId: (int) $order->id,
            actorUserId: $actor->userId, shopId: (int) $order->shop_id, metadata: [
                'grand_total' => (string) $order->grand_total, 'advance' => $order->advance_at_approval,
                'total_told' => $order->total_told_at !== null,
            ],
        ));
    }
}
