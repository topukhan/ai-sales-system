<?php

declare(strict_types=1);

namespace Tests\Platform;

use Illuminate\Http\UploadedFile;
use Tests\Support\FakeGemini;

/** A product is visible to the AI as soon as it exists, however it was made. */
class ProductVisibilityTest extends MessagingTestCase
{
    public function test_products_of_the_form_the_api_and_a_file_reach_the_ai_with_the_next_message(): void
    {
        $gemini = $this->fakeGemini();
        config()->set('messaging.auto_reply', 'ai');
        $this->a['source']->update(['authority_mode' => 'internal']);
        $this->giveAiKey($this->a['tenant']->id, $this->a['shop']->id);
        $gemini->plan(FakeGemini::calls(['searchCatalog', ['words' => ['shirt']]]), FakeGemini::reply('Yes.'));
        $shop = "/merchant/shops/{$this->a['shop']->id}";
        $this->signIn($this->a['user'], $this->a['tenant']->id);

        $this->postJson("{$shop}/products", ['name' => 'FormShirt', 'price' => '10'])->assertCreated();
        $upload = $this->post("{$shop}/imports", ['file' => UploadedFile::fake()->createWithContent('p.csv', "code,name,price\nF-1,FileShirt,20\n")], ['Accept' => 'application/json'])
            ->assertCreated();
        $import = "{$shop}/imports/{$upload->json('id')}";
        $preview = $this->putJson("{$import}/columns", ['columns' => $upload->json('columns')])->assertOk();
        $this->postJson("{$import}/save", ['revision' => $preview->json('revision')])->assertOk()->assertJsonPath('created', 1);

        $this->messenger(self::says('ann', 'mid.1', 'Do you have shirts?'))->assertOk();

        $found = array_column($gemini->results(1)[0]['response']['data']['products'], 'name');
        $this->assertEqualsCanonicalizing(['FormShirt', 'FileShirt'], $found);
    }
}
