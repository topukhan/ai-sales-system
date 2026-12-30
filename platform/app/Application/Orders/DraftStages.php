<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Orders\Enums\DraftStage;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Models\OrderQuote;

/** The one place that says at which stage a draft is, for the model and for the order form. */
final class DraftStages
{
    public function of(OrderDraft $draft): DraftStage
    {
        $chat = ['tenant_id' => $draft->tenant_id, 'conversation_id' => $draft->conversation_id];
        $quote = OrderQuote::query()->where($chat)->orderByDesc('id')->first();
        if ($quote?->result === OrderQuote::OPEN && $quote->draft_version === $draft->version) {
            return DraftStage::AwaitingYes;
        }
        // Name, phone and address stay after an order; the products do not.
        if (($draft->items ?? []) === [] && Order::query()->where($chat)->where('status', '!=', 'cancelled')->exists()) {
            return DraftStage::Ordered;
        }

        return $draft->missing() === [] ? DraftStage::ReadyForSummary : DraftStage::Collecting;
    }
}
