<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Catalog\Models\ProductSource;
use Illuminate\Support\Facades\File;

class ExternalCatalogModeTest extends ShopSetupTestCase
{
    public function test_it_is_off_unless_switched_on(): void
    {
        $this->assertFalse(config('catalog.external_mode_enabled'));
        $this->assertMatchesRegularExpression('/^CATALOG_EXTERNAL_MODE_ENABLED=false$/m', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_it_cannot_be_selected_anywhere_while_it_is_off(): void
    {
        $source = $this->a['source'];
        $source->update(['authority_mode' => 'internal']);
        $before = $this->databaseChecksum();

        $this->postJson("{$this->shop}/product-sources", ['name' => 'Site', 'authority_mode' => 'external_api'])
            ->assertUnprocessable()->assertJsonValidationErrorFor('authority_mode');
        $this->putJson("{$this->shop}/product-sources/{$source->id}", ['authority_mode' => 'external_api'])
            ->assertUnprocessable()->assertJsonValidationErrorFor('authority_mode');

        $this->assertSame($before, $this->databaseChecksum());
        $this->postJson("{$this->shop}/product-sources", ['name' => 'List', 'authority_mode' => 'internal'])->assertCreated();
        $this->putJson("{$this->shop}/product-sources/{$source->id}", ['authority_mode' => 'internal', 'name' => 'Renamed'])->assertOk();
    }

    public function test_it_can_be_selected_once_it_is_on(): void
    {
        config()->set('catalog.external_mode_enabled', true);

        $id = $this->postJson("{$this->shop}/product-sources", ['name' => 'Site', 'authority_mode' => 'internal'])->assertCreated()->json('id');
        $this->putJson("{$this->shop}/product-sources/{$id}", ['authority_mode' => 'external_api'])->assertOk();
        $this->postJson("{$this->shop}/product-sources", ['name' => 'Site', 'authority_mode' => 'external_api'])->assertCreated();

        $this->assertSame('external_api', ProductSource::query()->findOrFail($id)->authority_mode);
    }

    public function test_the_merchant_pages_do_not_offer_it(): void
    {
        $this->assertStringNotContainsString('external_api', (string) $this->setupPage()->getContent());

        $files = File::allFiles(resource_path('js/merchant'));
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertStringNotContainsString('external_api', (string) $file->getContents(), $file->getPathname());
            $this->assertStringNotContainsString('product-sources', (string) $file->getContents(), $file->getPathname());
        }
    }
}
