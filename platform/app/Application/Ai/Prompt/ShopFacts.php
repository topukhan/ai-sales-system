<?php

declare(strict_types=1);

namespace App\Application\Ai\Prompt;

use App\Domain\Conversations\Models\MerchantQuestion;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;

/** What the merchant has set. A value that nobody set is told as not set, never as 0. */
final class ShopFacts
{
    private const NOT_SET = 'not set';

    private const NOT_OFFERED = 'not offered';

    /** How many answered questions of a chat are told again. */
    private const ANSWERS = 10;

    public function __construct(private readonly OrderFacts $order) {}

    /** @return array<string, mixed> */
    public function for(int $tenantId, int $shopId, int $conversationId): array
    {
        $shop = Shop::query()->where('tenant_id', $tenantId)->findOrFail($shopId);
        $policy = ShopPolicy::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->first();
        $areas = DeliveryZone::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->where('is_active', true)->orderBy('id')->get()
            ->map(static fn (DeliveryZone $zone): array => ['area' => $zone->name, 'delivery_charge' => (string) $zone->charge])->all();
        $refund = trim((string) $policy?->refund_policy_text);

        return [
            'shop_name' => $shop->name,
            'currency' => $shop->currency,
            'delivery_areas' => $areas === [] ? self::NOT_SET : $areas,
            'cash_on_delivery' => $this->cashOnDelivery($policy),
            'free_delivery' => $this->freeDelivery($policy),
            'refund_policy' => $refund === '' ? self::NOT_SET : $refund,
            ...$this->questions($tenantId, $conversationId),
            ...$this->order->for($tenantId, $shopId, $conversationId),
        ];
    }

    /**
     * What the shop was asked in this chat, and only in this chat. Answers count like other facts of the shop.
     *
     * @return array<string, list<array<string, string>>>
     */
    private function questions(int $tenantId, int $conversationId): array
    {
        $chat = MerchantQuestion::query()->where('tenant_id', $tenantId)->where('conversation_id', $conversationId);
        $open = (clone $chat)->where('state', MerchantQuestion::OPEN)->orderBy('id')->get()
            ->map(static fn (MerchantQuestion $q): array => ['question' => $q->question])->all();
        $answered = $chat->where('state', MerchantQuestion::ANSWERED)->orderByDesc('id')->limit(self::ANSWERS)->get()->reverse()->values()
            ->map(static fn (MerchantQuestion $q): array => ['question' => $q->question, 'answer' => (string) $q->answer])->all();

        return ['questions_waiting_for_the_shop' => $open, 'answers_of_the_shop_in_this_chat' => $answered];
    }

    /** @return string|array<string, string> */
    private function cashOnDelivery(?ShopPolicy $policy): string|array
    {
        return match (true) {
            $policy === null => self::NOT_SET,
            ! $policy->cod_enabled => self::NOT_OFFERED,
            default => ['available' => 'yes', 'extra_fee' => $policy->cod_fee === null ? self::NOT_SET : (string) $policy->cod_fee],
        };
    }

    /** @return string|array<string, string> */
    private function freeDelivery(?ShopPolicy $policy): string|array
    {
        return match ($policy?->free_delivery_enabled) {
            null => self::NOT_SET,
            false => self::NOT_OFFERED,
            true => ['for_orders_from' => $policy->free_delivery_threshold === null ? self::NOT_SET : (string) $policy->free_delivery_threshold],
        };
    }
}
