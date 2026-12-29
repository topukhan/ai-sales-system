<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Catalog\AuthoritativeCatalogQueryService;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;

final class GetProductDetails implements Tool
{
    public function __construct(private readonly AuthoritativeCatalogQueryService $catalog) {}

    public function name(): string
    {
        return 'getProductDetails';
    }

    public function description(): string
    {
        return 'Gives price, availability and description of one product of this shop.';
    }

    public function rules(): InputRules
    {
        return new InputRules(['product_id' => ['type' => 'number', 'description' => 'The product_id from searchCatalog.']]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Read;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        $id = $arguments['product_id'];
        $item = $this->catalog->getAuthoritativeProduct($context->tenantId, $context->shopId, $id);
        // The same answer for a product of another shop and for one that does not exist.
        if ($item === null) {
            return ToolResult::refused('not_found');
        }

        return ToolResult::ok('details', [...ProductFacts::of($id, $item), 'description' => $item->description], [$id]);
    }
}
