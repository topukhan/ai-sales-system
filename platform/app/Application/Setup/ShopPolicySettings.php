<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Tenancy\Enums\AdvanceRule;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;

final class ShopPolicySettings
{
    public const FIELDS = [
        'refund_policy_text', 'handoff_timeout_minutes', 'cod_enabled', 'cod_fee',
        'free_delivery_enabled', 'free_delivery_threshold', 'advance_rule', 'advance_amount',
        'payment_accounts', 'payment_note',
    ];

    private const AMOUNTS = ['cod_fee', 'free_delivery_threshold', 'advance_amount'];

    public function __construct(private readonly SetupChange $change) {}

    /** @param  array<string, mixed>  $data  Validated. Fields that are not in it stay as they are. */
    public function update(ShopActor $actor, array $data): ShopPolicy
    {
        return $this->change->run($actor, Permission::ManageShopPoliciesAndPricing, function (?Shop $shop) use ($actor, $data): ShopPolicy {
            $policy = ShopPolicy::query()->firstOrNew(['tenant_id' => $actor->tenantId, 'shop_id' => $shop->id]);
            $policy->fill($this->withoutSameAccounts($policy, $this->stored($data)));
            $version = ['policy_version' => (int) $policy->policy_version + 1];
            $this->change->save($actor, 'policy.updated', 'shop_policy', $policy, array_combine(self::FIELDS, self::FIELDS), $version + [
                'updated_by_user_id' => $actor->userId,
            ], $version);

            return $policy->exists ? $policy->fresh() : $policy;
        });
    }

    /**
     * The database may give the keys of an account back in another order, which must not count as a change.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutSameAccounts(ShopPolicy $policy, array $data): array
    {
        if (isset($data['payment_accounts']) && $data['payment_accounts'] == $policy->payment_accounts) {
            unset($data['payment_accounts']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function stored(array $data): array
    {
        foreach (self::AMOUNTS as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = MoneyAmount::normalise($data[$field]);
            }
        }
        if (array_key_exists('free_delivery_enabled', $data) && ! $data['free_delivery_enabled']) {
            $data['free_delivery_threshold'] = null;
        }
        if (isset($data['advance_rule'])) {
            $rule = AdvanceRule::from($data['advance_rule']);
            $data['advance_amount'] = $rule === AdvanceRule::Off ? null : $data['advance_amount'];
        }

        if (isset($data['payment_accounts'])) {
            $data['payment_accounts'] = PaymentAccounts::normalise($data['payment_accounts']);
        }

        return $data;
    }
}
