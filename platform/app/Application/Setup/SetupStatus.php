<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Application\Ai\AiConnections;
use App\Application\Channels\ConnectionText;
use App\Application\Messaging\AutoReply;
use App\Application\Messaging\MessagingSettings;
use App\Domain\Channels\Models\Channel;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\ShopPolicy;

/**
 * Which settings a shop still misses and what the application does without them. The texts describe the code as it is:
 * when the behaviour behind a row changes, change the row. SetupStatusTest compares the two.
 */
final class SetupStatus
{
    /** Per setting: its name, what happens without it, and what cannot work without it. */
    private const SETTINGS = [
        'channel' => ['Messenger page, WhatsApp number or website chat', 'Customers cannot write to this shop.', 'Receiving messages'],
        'channel_connection' => ['Working connection to each channel', 'Messages of that channel do not arrive, or replies wait until it is connected again. See the channel below.', 'Receiving messages or sending replies'],
        'delivery_areas' => ['Delivery areas', 'An order has no delivery charge and no total, unless delivery is free, and it cannot be confirmed.', null],
        'cod_fee' => ['Cash-on-delivery fee', 'Cash on delivery is available, but its fee is not set: such an order has no total and cannot be confirmed.', null],
        'free_delivery' => ['Free-delivery limit', 'No order gets free delivery, whatever its total.', null],
        'advance_rule' => ['Advance payment', 'Off. Cash-on-delivery orders do not wait for a payment.', null],
        'refund_policy' => ['Refund policy', 'Questions about refunds and returns go to a person.', null],
        'handoff_timeout' => ['Reply time limit', 'No apology is sent when a person takes long to reply.', null],
        'ai_key' => ['AI key', 'The AI is off. People handle the chats.', 'AI replies'],
    ];

    public function __construct(private readonly MessagingSettings $messaging, private readonly AiConnections $connections) {}

    /** @return list<array{key: string, label: string, is_missing: bool, default: string, blocks: ?string}> */
    public function for(int $tenantId, int $shopId): array
    {
        $missing = $this->missing($tenantId, $shopId);
        $rows = [];
        foreach (self::SETTINGS as $key => [$label, $default, $blocks]) {
            $rows[] = ['key' => $key, 'label' => $label, 'is_missing' => $missing[$key], 'default' => $default, 'blocks' => $blocks];
        }

        return array_map(fn (array $row): array => $row['key'] === 'ai_key' ? [...$row, ...$this->withoutAiKey()] : $row, $rows);
    }

    /** @return array<string, bool> */
    private function missing(int $tenantId, int $shopId): array
    {
        $channels = Channel::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)
            ->whereIn('type', ['messenger', 'whatsapp', 'website'])->whereNotNull('active_identifier')->get();
        $policy = ShopPolicy::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->first();

        return [
            'channel' => $channels->isEmpty(),
            'channel_connection' => $channels->isEmpty() || $channels->contains(static fn (Channel $channel): bool => ConnectionText::problem($channel) !== null),
            'delivery_areas' => DeliveryZone::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->where('is_active', true)->doesntExist(),
            'cod_fee' => $policy?->cod_fee === null && ($policy?->cod_enabled ?? true),
            'free_delivery' => $policy?->free_delivery_enabled === null,
            'advance_rule' => $policy?->advance_rule === null,
            'refund_policy' => trim((string) $policy?->refund_policy_text) === '',
            'handoff_timeout' => $policy?->handoff_timeout_minutes === null,
            'ai_key' => $this->connections->for($tenantId, $shopId) === null,
        ];
    }

    /**
     * The settings of this server decide who answers at all.
     *
     * @return array{default?: string, blocks?: ?string}
     */
    private function withoutAiKey(): array
    {
        $answeredBy = $this->messaging->autoReply();

        return match ($answeredBy) {
            AutoReply::Off => ['default' => 'Automatic replies are switched off on this server. People handle the chats.'],
            AutoReply::Fixed => ['default' => 'Every customer gets the same fixed text of this server. The AI is off.'],
            AutoReply::Ai => [],
        };
    }
}
