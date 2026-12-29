<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\AiAnswer;
use App\Domain\Ai\DTOs\AiRequest;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolCall;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Tenancy\Models\AiProviderConfig;
use Illuminate\Testing\TestResponse;
use Tests\Support\ScriptedGateway;

/** A second provider and a new tool are added as a developer would add them: one class and one line each. */
class AiProviderTest extends AiTestCase
{
    public function test_a_second_provider_and_a_new_tool_work_without_any_other_change(): void
    {
        config()->push('assistant.profiles.sales.tools', ShopHoursTool::class);
        $gateway = ScriptedGateway::install(static fn (AiRequest $request): AiAnswer => $request->rounds === []
            ? AiAnswer::calls([new ToolCall('shopHours', [])])
            : AiAnswer::reply(['topic' => 'other', 'text' => "We are open {$request->rounds[0][0]->result->data['hours']}."]));
        $this->save(['provider' => ScriptedGateway::NAME, 'api_key' => 'fake-second-key-01'])->assertOk();

        $this->customerSays('When are you open?');

        $this->assertSame(['We are open all day.'], $this->meta->texts());
        $this->assertContains('shopHours', array_column($gateway->requests[0]->tools, 'name'));
        $used = $gateway->requests[0]->credentials;
        $this->assertSame(['scripted', 'scripted-1', 'fake-second-key-01'], [$used->provider, $used->model, $used->apiKey]);
        $this->assertSame([], $this->gemini->requests(), 'The other provider must see nothing, not even that there was a message.');
    }

    public function test_the_shop_uses_the_provider_it_saved_last_and_each_key_goes_to_its_own_provider(): void
    {
        $gateway = ScriptedGateway::install();
        $this->save(['provider' => ScriptedGateway::NAME, 'api_key' => 'fake-second-key-01'])->assertOk();
        $this->customerSays('Hi');
        // Back to the first one, whose key is still stored: an empty field keeps it.
        $this->save(['provider' => 'gemini'])->assertOk();
        $this->customerSays('Hi again', 2);

        $this->assertCount(1, $gateway->requests);
        $this->assertSame([self::KEY], array_column($this->gemini->requests(), 'key'));
        $this->assertStringNotContainsString('fake-second-key-01', $this->gemini->requests()[0]['raw']);
    }

    public function test_a_provider_without_a_gateway_cannot_be_chosen_and_a_stored_one_is_not_used(): void
    {
        foreach (['openai', ScriptedGateway::NAME, 'fake'] as $provider) {
            $this->save(['provider' => $provider, 'api_key' => 'fake-other-key-01'])->assertUnprocessable()->assertJsonValidationErrors('provider');
        }
        AiProviderConfig::query()->update(['provider' => 'openai']);

        $this->customerSays('Hi');

        $this->assertSame([[], 'ai_key_missing'], [$this->gemini->requests(), $this->summary()[2]]);
    }

    public function test_the_setup_page_offers_the_providers_and_keeps_the_model(): void
    {
        ScriptedGateway::install();
        $page = fn (): TestResponse => $this->getJson("/merchant/shops/{$this->a['shop']->id}/setup")->assertOk();
        $this->save(['provider' => 'gemini', 'model' => 'models/gemini-x.1'])->assertOk();

        $page()->assertJsonPath('ai_key.model', 'models/gemini-x.1')->assertJsonPath('ai_key.provider', 'gemini')
            ->assertJsonPath('ai_providers', [
                ['name' => 'gemini', 'label' => 'Google Gemini', 'default_model' => 'gemini-3.5-flash-lite'],
                ['name' => 'scripted', 'label' => 'Scripted', 'default_model' => 'scripted-1'],
            ]);
        $this->assertStringNotContainsString(self::KEY, (string) $page()->getContent());

        $this->save(['provider' => 'gemini', 'model' => ''])->assertOk();
        $page()->assertJsonPath('ai_key.model', null);
        foreach (['two words', '../secret', 'x?key=1', str_repeat('a', 101)] as $model) {
            $this->save(['provider' => 'gemini', 'model' => $model])->assertUnprocessable()->assertJsonValidationErrors('model');
        }
    }

    /** @param  array<string, mixed>  $input */
    private function save(array $input): TestResponse
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)->putJson("/merchant/shops/{$this->a['shop']->id}/secrets", $input);
    }
}

/** A tool that exists only in this test. */
final class ShopHoursTool implements Tool
{
    public function name(): string
    {
        return 'shopHours';
    }

    public function description(): string
    {
        return 'When the shop is open.';
    }

    public function rules(): InputRules
    {
        return new InputRules([]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Read;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        return ToolResult::ok('hours', ['hours' => 'all day']);
    }
}
