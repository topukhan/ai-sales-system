<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Catalog\AuthoritativeCatalogQueryService;
use App\Application\Catalog\ProductSearch;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;

final class SearchCatalog implements Tool
{
    public function __construct(private readonly ProductSearch $search, private readonly AuthoritativeCatalogQueryService $catalog) {}

    public function name(): string
    {
        return 'searchCatalog';
    }

    public function description(): string
    {
        return 'Finds products of this shop by words in their name, code or description. Returns the best matches and how many match in all.';
    }

    public function rules(): InputRules
    {
        return new InputRules(['words' => ['type' => 'texts', 'description' => 'Up to 10 words. Give Bangla, English and Banglish spellings together.']]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Read;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        $found = $this->search->forAssistant($context->tenantId, $context->shopId, implode(' ', $arguments['words']));
        $products = [];
        foreach ($found['products'] as $product) {
            $item = $this->catalog->getAuthoritativeProduct($context->tenantId, $context->shopId, (int) $product->id);
            if ($item !== null) {
                $products[] = ProductFacts::of((int) $product->id, $item);
            }
        }

        return ToolResult::ok(
            $products === [] ? 'no_match' : 'found',
            ['total_matches' => $found['total'], 'products' => $products],
            array_column($products, 'product_id'),
        );
    }
}
