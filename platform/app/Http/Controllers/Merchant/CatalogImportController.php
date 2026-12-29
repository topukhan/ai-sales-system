<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Catalog\CatalogImports;
use App\Application\Setup\ShopActor;
use App\Domain\Catalog\Import\ColumnGuess;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** The three steps of a product file: upload, preview with the chosen columns, save. */
final class CatalogImportController extends Controller
{
    private const TOO_LARGE = 'The file may be at most 1 MB.';

    public function __construct(private readonly ContextStore $contextStore, private readonly CatalogImports $imports) {}

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor();
        $request->validate(['file' => ['required', 'file', 'max:1024']], ['file.max' => self::TOO_LARGE, 'file.uploaded' => self::TOO_LARGE]);

        return response()->json($this->imports->upload($actor, (string) $request->file('file')->get()), 201);
    }

    public function columns(Request $request, int $shop, int $import): JsonResponse
    {
        $actor = $this->actor();
        $rules = ['columns' => ['required', 'array']];
        foreach (array_keys(ColumnGuess::FIELDS) as $field) {
            $rules["columns.{$field}"] = [$field === 'sku' ? 'required' : 'nullable', 'integer', 'min:0'];
        }
        $chosen = $request->validate($rules)['columns'];
        $columns = array_map(
            static fn (string $field): ?int => isset($chosen[$field]) ? (int) $chosen[$field] : null,
            array_combine(array_keys(ColumnGuess::FIELDS), array_keys(ColumnGuess::FIELDS)),
        );

        return response()->json($this->imports->preview($actor, $import, $columns));
    }

    public function save(Request $request, int $shop, int $import): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate(['revision' => ['required', 'string', 'max:36']]);

        return response()->json($this->imports->save($actor, $import, $data['revision']));
    }

    private function actor(): ShopActor
    {
        $actor = ShopActor::inShop($this->contextStore);
        Gate::authorize(Permission::ManageCatalog->value, [$actor->shopId]);

        return $actor;
    }
}
