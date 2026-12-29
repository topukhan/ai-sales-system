<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Orders\OrderDrafts;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Catalog\SearchText;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Services\OrderAmounts;
use App\Domain\Tenancy\Models\ShopPolicy;

final class SetOrderDetail implements Tool
{
    /** The longest value of each field. */
    private const LONGEST = ['name' => 191, 'phone' => 40, 'address' => 1000, 'area' => 191, 'payment_method' => 10];

    public function __construct(private readonly TurnOrder $turn, private readonly OrderDrafts $drafts) {}

    public function name(): string
    {
        return 'setOrderDetail';
    }

    public function description(): string
    {
        return 'Saves one detail of the order of this chat, as the customer gave it.';
    }

    public function rules(): InputRules
    {
        return new InputRules([
            'field' => ['type' => 'text', 'options' => array_keys(self::LONGEST), 'description' => 'Which detail.'],
            'value' => ['type' => 'text', 'description' => 'For area: a name from delivery_areas. For payment_method: cod, or prepaid when the customer wants to pay before.'],
        ]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Draft;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        $field = $arguments['field'];
        $value = trim($arguments['value']);
        if (mb_strlen($value) > self::LONGEST[$field] || ($field === 'payment_method' && ! in_array($value, OrderAmounts::PAYMENT_METHODS, true))) {
            return ToolResult::refused('invalid_value');
        }

        return $this->turn->run($context, fn (Conversation $chat): ToolResult => $this->save($chat, $field, $value));
    }

    private function save(Conversation $chat, string $field, string $value): ToolResult
    {
        $shop = ['tenant_id' => $chat->tenant_id, 'shop_id' => $chat->shop_id];
        if ($value === 'cod' && $field === 'payment_method' && ShopPolicy::query()->where($shop)->value('cod_enabled') === false) {
            return ToolResult::refused('cod_not_offered');
        }
        $fields = match ($field) {
            'name' => ['customer_name' => $value],
            'phone' => ['phone' => $value],
            'address' => ['delivery_address' => $value],
            'area' => ['area' => $value, 'delivery_zone_id' => $this->zoneId($shop, $value)],
            default => ['payment_method' => $value],
        };

        try {
            $draft = $this->drafts->change($chat, $fields);
        } catch (OrderDomainException) {
            // Only a phone number can be refused here: nothing else is checked against anything.
            return ToolResult::refused('invalid_phone');
        }

        return ToolResult::ok('draft_saved', ['missing' => TurnOrder::missing($draft)]
            + ($field === 'area' ? ['area_is_listed' => $draft->delivery_zone_id !== null] : []));
    }

    /**
     * An area that is not in the list is kept as written, and its charge is not set.
     *
     * @param  array<string, int>  $shop
     */
    private function zoneId(array $shop, string $name): ?int
    {
        $zone = DeliveryZone::query()->where($shop)->where('is_active', true)->orderBy('id')->get()
            ->first(static fn (DeliveryZone $zone): bool => SearchText::of($zone->name) === SearchText::of($name));

        return $zone === null ? null : (int) $zone->id;
    }
}
