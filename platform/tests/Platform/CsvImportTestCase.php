<?php

declare(strict_types=1);

namespace Tests\Platform;

use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/** The three steps of a CSV import, as the browser sends them. */
abstract class CsvImportTestCase extends ShopSetupTestCase
{
    protected function upload(string $content, ?string $shop = null): TestResponse
    {
        return $this->post(($shop ?? $this->shop).'/imports', ['file' => UploadedFile::fake()->createWithContent('products.csv', $content)], ['Accept' => 'application/json']);
    }

    /**
     * Uploads and previews with the guessed columns.
     *
     * @param  array<string, ?int>|null  $columns
     * @return array{url: string, preview: array<string, mixed>}
     */
    protected function preview(string $content, ?array $columns = null): array
    {
        $upload = $this->upload($content)->assertCreated();
        $url = "{$this->shop}/imports/{$upload->json('id')}";

        return ['url' => $url, 'preview' => $this->putJson("{$url}/columns", ['columns' => $columns ?? $upload->json('columns')])->assertOk()->json()];
    }

    /** @param  array{url: string, preview: array<string, mixed>}  $import */
    protected function save(array $import): TestResponse
    {
        return $this->postJson("{$import['url']}/save", ['revision' => $import['preview']['revision']]);
    }

    /** @return array<string, mixed> */
    protected function import(string $content): array
    {
        return $this->save($this->preview($content))->assertOk()->json();
    }

    /** @return array<string, array<string, mixed>> The shop's own products as the merchant's list shows them, by code. */
    protected function products(): array
    {
        $listed = $this->getJson("{$this->shop}/products")->assertOk()->json('data');

        return array_column(array_filter($listed, static fn (array $product): bool => $product['editable']), null, 'sku');
    }
}
