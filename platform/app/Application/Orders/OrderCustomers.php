<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Models\Order;

/** Whose order it is. Nothing is ever merged. The caller holds the locks on the identity and the conversation. */
final class OrderCustomers
{
    /** The customer of the chat, unless the phone differs. A first order links customer and chat. */
    public function for(Conversation $chat, string $phone, string $name): int
    {
        $known = $chat->customer_id === null ? null : Customer::query()->where('tenant_id', $chat->tenant_id)->find($chat->customer_id);
        if ($known !== null && ($known->normalized_phone === null || $known->normalized_phone === $phone)) {
            if ($known->normalized_phone === null) {
                $known->update(['normalized_phone' => $phone]);
            }

            return (int) $known->id;
        }

        // Another phone: the customer an earlier order of this chat with that phone has, or a new one.
        $earlier = Order::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('normalized_phone', $phone)->value('customer_id');
        $id = (int) ($earlier ?? Customer::query()->create([
            'tenant_id' => $chat->tenant_id, 'normalized_phone' => $phone, 'display_name' => $name,
        ])->id);
        if ($known === null) {
            $chat->update(['customer_id' => $id]);
            // So that a later chat of this person at the channel is the same customer.
            ChannelIdentity::query()->whereKey($chat->channel_identity_id)->whereNull('customer_id')->update(['customer_id' => $id]);
        }

        return $id;
    }

    /** Only a phone that belongs to another customer is worth a warning. */
    public function isPhoneOfAnother(int $tenantId, string $phone, int $customerId): bool
    {
        return Customer::query()->where('tenant_id', $tenantId)->where('normalized_phone', $phone)->where('id', '!=', $customerId)->exists();
    }
}
