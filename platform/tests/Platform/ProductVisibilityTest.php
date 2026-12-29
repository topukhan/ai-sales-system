<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Tenancy\Models\AiProviderConfig;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/** A product is visible to the AI as soon as it exists, however it was made. */
class ProductVisibilityTest extends MessagingTestCase
{
    public function test_products_of_the_form_the_api_and_a_file_reach_the_ai_with_the_next_message(): void
    {
        config()->set(['messaging.auto_reply' => 'ai', 'ai.provider' => 'gemini']);
        $this->a['source']->update(['authority_mode' => 'internal']);
        AiProviderConfig::query()->create(['tenant_id' => $this->a['tenant']->id, 'provider' => 'gemini', 'encrypted_api_key' => 'fake-ai-key-0000000001']);
        $asked = [];
        Http::fake(function (ClientRequest $request) use (&$asked) {
            if (str_starts_with($request->url(), $this->meta->url)) {
                return null;
            }
            $asked[] = $request->body();

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['reply_text' => 'Yes.', 'intent' => 'general'])]]]]]]);
        });
        $shop = "/merchant/shops/{$this->a['shop']->id}";
        $this->signIn($this->a['user'], $this->a['tenant']->id);

        $this->postJson("{$shop}/products", ['name' => 'FormShirt', 'price' => '10'])->assertCreated();
        $upload = $this->post("{$shop}/imports", ['file' => UploadedFile::fake()->createWithContent('p.csv', "code,name,price\nF-1,FileShirt,20\n")], ['Accept' => 'application/json'])
            ->assertCreated();
        $import = "{$shop}/imports/{$upload->json('id')}";
        $preview = $this->putJson("{$import}/columns", ['columns' => $upload->json('columns')])->assertOk();
        $this->postJson("{$import}/save", ['revision' => $preview->json('revision')])->assertOk()->assertJsonPath('created', 1);

        $this->messenger(self::says('ann', 'mid.1', 'Do you have shirts?'))->assertOk();

        $this->assertCount(1, $asked);
        $this->assertStringContainsString('FormShirt', $asked[0]);
        $this->assertStringContainsString('FileShirt', $asked[0]);
    }
}
