<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Application\Messaging\AutoReply;
use App\Application\Messaging\MessagingSettings;
use App\Domain\Channels\Models\Channel;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\AiProviderConfig;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Support\Collection;

/**
 * Which settings a shop still misses and what the application does without them. The texts describe the code as it is:
 * when the behaviour behind a row changes, change the row. SetupStatusTest compares the two.
 */
final class SetupStatus
{
    /** Per setting: its name, what happens without it, and what cannot work without it. */
    private const SETTINGS = [
        'channel' => ['Messenger or WhatsApp channel', 'Customers cannot write to this shop.', 'Receiving messages'],
        'channel_token' => ['Access token of each channel', 'Replies cannot be sent to the customer.', 'Sending replies'],
        'delivery_areas' => ['Delivery areas', 'Orders get a delivery charge of 0.00, so the total leaves delivery out.', null],
        'cod_fee' => ['Cash-on-delivery fee', 'Cash on delivery is available and costs the customer nothing extra.', null],
        'free_delivery' => ['Free-delivery limit', 'No order gets free delivery, whatever its total.', null],
        'advance_rule' => ['Advance payment', 'Off. Cash-on-delivery orders do not wait for a payment.', null],
        'refund_policy' => ['Refund policy', 'Questions with the word "refund" go to a person. The AI may answer others, such as those in Bangla, without a policy.', null],
        'handoff_timeout' => ['Reply time limit', 'No apology is sent when a person takes long to reply.', null],
        'ai_key' => ['AI key', 'The AI is off. People handle the chats.', 'AI replies'],
    ];

    public function __construct(private readonly MessagingSettings $messaging) {}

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
        $channels = $this->channels($tenantId, $shopId);
        $policy = ShopPolicy::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->first();

        return [
            'channel' => $channels->isEmpty(),
            'channel_token' => $channels->isEmpty() || $channels->contains(static fn (Channel $channel): bool => (string) $channel->encrypted_credentials === ''),
            'delivery_areas' => DeliveryZone::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)->where('is_active', true)->doesntExist(),
            'cod_fee' => $policy?->cod_fee === null && ($policy?->cod_enabled ?? true),
            'free_delivery' => $policy?->free_delivery_enabled === null,
            'advance_rule' => $policy?->advance_rule === null,
            'refund_policy' => trim((string) $policy?->refund_policy_text) === '',
            'handoff_timeout' => $policy?->handoff_timeout_minutes === null,
            'ai_key' => ! (AiProviderConfig::usedBy($tenantId, $shopId)?->hasKey() ?? false),
        ];
    }

    /** @return Collection<int, Channel> */
    private function channels(int $tenantId, int $shopId): Collection
    {
        return Channel::query()->where('tenant_id', $tenantId)->where('shop_id', $shopId)
            ->where('status', 'active')->whereIn('type', ['messenger', 'whatsapp'])->get();
    }

    /**
     * The settings of this server decide who answers at all, and may answer without a merchant's key.
     *
     * @return array{default?: string, blocks?: ?string}
     */
    private function withoutAiKey(): array
    {
        $answeredBy = $this->messaging->autoReply();

        return match (true) {
            $answeredBy === AutoReply::Off => ['default' => 'Automatic replies are switched off on this server. People handle the chats.'],
            $answeredBy === AutoReply::Fixed => ['default' => 'Every customer gets the same fixed text of this server. The AI is off.'],
            config('ai.provider') !== 'gemini' => ['default' => 'Built-in test answers are used. No real AI is connected.', 'blocks' => 'Real AI replies'],
            trim((string) config('ai.gemini.key')) !== '' => ['default' => 'The AI answers with the key of this platform.', 'blocks' => null],
            default => [],
        };
    }
}
