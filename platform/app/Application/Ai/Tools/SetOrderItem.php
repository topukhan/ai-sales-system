<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Orders\OrderDrafts;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Catalog\Models\Product;
use App\Domain\Conversations\Models\Conversation;

/** In the record of a call, product IDs are those without a price: the team is asked about them with the reply. */
final class SetOrderItem implements Tool
{
    private const MOST_PIECES = 1000;

    public function __construct(private readonly TurnOrder $turn, private readonly OrderDrafts $drafts) {}

    public function name(): string
    {
        return 'setOrderItem';
    }

    public function description(): string
    {
        return 'Puts one product into the order of this chat, or changes how many; quantity 0 removes it. For price_not_set the team is asked already and the product is not ordered.';
    }

    public function rules(): InputRules
    {
        return new InputRules([
            'product_id' => ['type' => 'number', 'description' => 'The product_id from searchCatalog.'],
            'quantity' => ['type' => 'number', 'description' => 'How many pieces in all, not how many more.'],
        ]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Draft;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        ['product_id' => $productId, 'quantity' => $quantity] = $arguments;
        if ($quantity < 0 || $quantity > self::MOST_PIECES) {
            return ToolResult::refused('invalid_quantity');
        }

        return $this->turn->run($context, fn (Conversation $chat): ToolResult => $this->set($chat, $productId, $quantity));
    }

    private function set(Conversation $chat, int $productId, int $quantity): ToolResult
    {
        $unpriced = $this->drafts->dropUnorderable($chat);
        if ($quantity > 0) {
            $product = Product::query()->where('tenant_id', $chat->tenant_id)->where('shop_id', $chat->shop_id)
                ->where('is_active', true)->find($productId);
            if ($product === null) {
                return ToolResult::refused('not_found');
            }
            if (bccomp((string) $product->price, '0', 2) === 0) {
                return ToolResult::ok('price_not_set', ['product' => $product->name], array_values(array_unique([...$unpriced, $productId])));
            }
        }
        $quantities = array_column($this->drafts->of($chat)->items ?? [], 'quantity', 'product_id');
        $quantities[$productId] = $quantity;
        $quantities = array_filter($quantities);
        if (count($quantities) > OrderDrafts::MOST_PRODUCTS) {
            return ToolResult::ok('handoff_requested', ['reason' => 'large_order']);
        }
        $items = array_map(static fn (int $id, int $pieces): array => ['product_id' => $id, 'quantity' => $pieces], array_keys($quantities), $quantities);
        $draft = $this->drafts->change($chat, ['items' => $items]);

        return ToolResult::ok('draft_saved', ['missing' => TurnOrder::missing($draft)], $unpriced);
    }
}
