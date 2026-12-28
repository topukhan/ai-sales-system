<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use App\Domain\Tenancy\Models\AiProviderConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/** Channel tokens and the AI key: stored encrypted, shown at most as their last four characters. All values are fake. */
class ShopCredentialsTest extends ShopSetupTestCase
{
    private const SECRET = 'fake-secret-value-DO-NOT-SHOW-ab12';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_a_channel_token_is_encrypted_and_only_its_end_is_shown(): void
    {
        $channel = $this->createChannel(['access_token' => self::SECRET])->assertCreated();
        $id = $channel->json('id');

        $channel->assertExactJson([
            'id' => $id, 'type' => 'whatsapp', 'name' => 'Sales', 'external_identifier' => '5551234567', 'status' => 'active',
            'access_token' => ['is_set' => true, 'last_four' => 'ab12'],
        ]);
        $this->assertAudited('channel.created', 'channel', $id, ['type', 'name', 'external_identifier', 'access_token']);
        $this->assertSame(self::SECRET, Channel::query()->findOrFail($id)->encrypted_credentials);
        $this->assertSecretIsNowhere([$channel, $this->setupPage(), $this->getJson('/merchant/audit-logs')]);
    }

    public function test_an_empty_token_keeps_the_stored_one_and_removing_it_is_a_separate_step(): void
    {
        $id = $this->createChannel(['access_token' => self::SECRET])->json('id');
        $url = "{$this->shop}/channels/{$id}";

        foreach ([['access_token' => ''], ['access_token' => null], []] as $empty) {
            $this->patchJson($url, ['name' => 'Renamed'] + $empty)->assertOk()->assertJsonPath('access_token.last_four', 'ab12');
        }
        $this->assertAudited('channel.updated', 'channel', $id, ['name']);
        $this->assertSame(self::SECRET, Channel::query()->findOrFail($id)->encrypted_credentials);

        $this->patchJson($url, ['access_token' => 'another-fake-secret-cd34'])->assertOk()->assertJsonPath('access_token.last_four', 'cd34');
        $this->assertAudited('channel.updated', 'channel', $id, ['access_token']);

        $this->patchJson($url, ['remove_access_token' => true])->assertOk()->assertJsonPath('access_token', ['is_set' => false, 'last_four' => null]);
        $this->assertAudited('channel.updated', 'channel', $id, ['access_token']);
        $this->assertNull(DB::table('channels')->where('id', $id)->value('encrypted_credentials'));
    }

    public function test_a_new_value_and_its_removal_cannot_be_sent_together(): void
    {
        $id = $this->createChannel(['access_token' => self::SECRET])->json('id');
        $before = $this->databaseChecksum();

        $this->patchJson("{$this->shop}/channels/{$id}", ['access_token' => 'new-fake-secret-000', 'remove_access_token' => true])
            ->assertUnprocessable()->assertJsonValidationErrorFor('access_token');
        $this->saveKey(['api_key' => 'new-fake-secret-000', 'remove_api_key' => true])->assertUnprocessable()->assertJsonValidationErrorFor('api_key');

        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_any_ai_key_is_saved_encrypted_without_calling_the_provider(): void
    {
        $response = $this->saveKey(['api_key' => self::SECRET])->assertOk()
            ->assertExactJson(['provider' => 'gemini', 'is_set' => true, 'last_four' => 'ab12']);
        $config = AiProviderConfig::query()->sole();

        $this->assertSame(self::SECRET, $config->encrypted_api_key);
        $this->assertAudited('ai_key.saved', 'ai_provider_config', $config->id, ['api_key']);
        $this->assertSecretIsNowhere([$response, $this->setupPage(), $this->getJson('/merchant/audit-logs')]);
        Http::assertNothingSent();
    }

    public function test_an_empty_ai_key_keeps_the_stored_one_and_removing_it_is_a_separate_step(): void
    {
        $this->saveKey(['api_key' => self::SECRET])->assertOk();
        $before = $this->databaseChecksum();

        $this->saveKey(['api_key' => ''])->assertOk()->assertJsonPath('last_four', 'ab12');
        $this->saveKey([])->assertOk()->assertJsonPath('last_four', 'ab12');
        $this->assertSame($before, $this->databaseChecksum());

        $this->saveKey(['api_key' => 'another-fake-secret-cd34'])->assertOk()->assertJsonPath('last_four', 'cd34');
        $id = AiProviderConfig::query()->sole()->id;

        $this->saveKey(['remove_api_key' => true])->assertOk()->assertJsonPath('is_set', false);
        $this->assertAudited('ai_key.removed', 'ai_provider_config', $id, ['api_key']);
        $this->assertSame(0, AiProviderConfig::query()->count());

        // Nothing stored and nothing sent: there is nothing to do.
        $before = $this->databaseChecksum();
        $this->saveKey(['remove_api_key' => true])->assertOk()->assertJsonPath('is_set', false);
        $this->saveKey([])->assertOk()->assertJsonPath('is_set', false);
        $this->assertSame($before, $this->databaseChecksum());
    }

    /** The key goes to whichever provider answers, so a name we cannot serve would send it to the wrong company. */
    public function test_a_provider_we_cannot_use_is_refused(): void
    {
        $this->saveKey(['provider' => 'other', 'api_key' => self::SECRET])->assertUnprocessable()->assertJsonValidationErrorFor('provider');

        $this->assertSame(0, AiProviderConfig::query()->count());
    }

    public function test_a_short_secret_shows_nothing(): void
    {
        $this->saveKey(['api_key' => 'short-fake-key'])->assertOk()->assertJsonPath('is_set', true)->assertJsonPath('last_four', null);
    }

    public function test_a_refused_secret_is_not_repeated_kept_or_logged(): void
    {
        $log = storage_path('logs/credentials-'.getmypid().'.log');
        config()->set('logging.channels.credentials', ['driver' => 'single', 'path' => $log]);
        Log::setDefaultDriver('credentials');
        $broken = self::SECRET.' with spaces';

        try {
            $id = $this->a['channel']->id;
            $refusals = [];
            foreach ([
                ['PUT', 'secrets', ['provider' => 'gemini', 'api_key' => $broken], 'api_key'],
                ['PUT', 'secrets', ['provider' => 'gemini', 'api_key' => str_repeat(self::SECRET, 40)], 'api_key'],
                ['PUT', 'secrets', ['provider' => 'gemini', 'api_key' => [self::SECRET]], 'api_key'],
                ['PATCH', "channels/{$id}", ['access_token' => $broken], 'access_token'],
                ['POST', 'channels', ['type' => 'whatsapp', 'name' => 'x', 'external_identifier' => 'not digits', 'access_token' => self::SECRET], 'external_identifier'],
                ['PUT', "product-sources/{$this->a['source']->id}", ['api_token' => $broken, 'webhook_secret' => $broken], 'api_token'],
            ] as [$method, $path, $body, $field]) {
                $refusals[] = $this->json($method, "{$this->shop}/{$path}", $body)->assertUnprocessable()->assertJsonValidationErrorFor($field);
                // A plain form is redirected back with its input. The secret must not be part of that.
                $this->call($method, "{$this->shop}/{$path}", $body)->assertRedirect();
                $this->assertStringNotContainsString(self::SECRET, (string) json_encode(session()->all()));
            }

            // The database fails while it holds the encrypted value.
            Schema::table('ai_provider_configs', fn ($table) => $table->dropColumn('encrypted_api_key'));
            $refusals[] = $this->saveKey(['api_key' => self::SECRET])->assertServerError();
            $this->assertStringContainsString('encrypted_api_key', (string) file_get_contents($log));
            $this->assertStringNotContainsString(self::SECRET, (string) file_get_contents($log));

            foreach ($refusals as $refusal) {
                $this->assertStringNotContainsString(self::SECRET, (string) $refusal->getContent());
            }
        } finally {
            is_file($log) && unlink($log);
        }
    }

    public function test_an_id_used_elsewhere_is_refused_without_saying_by_whom(): void
    {
        $b = $this->seedTenantFixture('holder');
        $b['channel']->update(['external_identifier' => '100200300']);
        $this->createChannel(['type' => 'messenger', 'external_identifier' => '100200400'])->assertCreated();
        $own = $this->createChannel(['type' => 'messenger', 'external_identifier' => '100200500'])->assertCreated()->json('id');
        $before = $this->databaseChecksum();

        $answers = [
            $this->createChannel(['type' => 'messenger', 'external_identifier' => '100200300']), // Another business has it.
            $this->createChannel(['type' => 'messenger', 'external_identifier' => '100200400']), // This shop has it.
            $this->patchJson("{$this->shop}/channels/{$own}", ['external_identifier' => '100200300']),
        ];

        foreach ($answers as $answer) {
            $answer->assertUnprocessable()->assertJsonValidationErrorFor('external_identifier');
            $this->assertSame($answers[0]->json(), $answer->json());
            foreach (['holder', $b['channel']->name, 'SQL', 'Duplicate'] as $hint) {
                $this->assertStringNotContainsString($hint, (string) $answer->getContent());
            }
        }
        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_a_channel_with_chats_keeps_its_id(): void
    {
        $url = "{$this->shop}/channels/{$this->a['channel']->id}";
        $this->patchJson($url, ['external_identifier' => '100200600'])->assertUnprocessable()->assertJsonValidationErrorFor('external_identifier');

        // The form sends the unchanged ID along with every other change.
        $this->patchJson($url, ['name' => 'Renamed', 'external_identifier' => $this->a['channel']->external_identifier])->assertOk();

        $new = $this->createChannel([])->json('id');
        $this->patchJson("{$this->shop}/channels/{$new}", ['external_identifier' => '5557654321'])->assertOk()->assertJsonPath('external_identifier', '5557654321');
    }

    public function test_a_channel_can_be_switched_off_and_on(): void
    {
        $url = "{$this->shop}/channels/{$this->a['channel']->id}";

        $this->patchJson($url, ['status' => 'inactive'])->assertOk()->assertJsonPath('status', 'inactive');
        $this->assertAudited('channel.updated', 'channel', $this->a['channel']->id, ['status']);
        $this->patchJson($url, ['status' => 'active'])->assertOk()->assertJsonPath('status', 'active');
        $this->patchJson($url, ['status' => 'deleted'])->assertUnprocessable();
    }

    public function test_an_empty_product_source_secret_keeps_the_stored_one(): void
    {
        $url = "{$this->shop}/product-sources/{$this->a['source']->id}";
        $this->putJson($url, ['api_token' => self::SECRET, 'webhook_secret' => self::SECRET])->assertOk();

        $this->putJson($url, ['api_token' => '', 'webhook_secret' => null])->assertOk()
            ->assertJsonPath('has_api_token', true)->assertJsonPath('has_webhook_secret', true);
        $this->assertSame(self::SECRET, $this->a['source']->fresh()->encrypted_api_token);

        $this->putJson($url, ['remove_api_token' => true, 'remove_webhook_secret' => true])->assertOk()
            ->assertJsonPath('has_api_token', false)->assertJsonPath('has_webhook_secret', false);
        $this->assertAudited('product_source.updated', 'product_source', $this->a['source']->id, ['api_token', 'webhook_secret']);
    }

    /** @param  array<string, mixed>  $input */
    private function createChannel(array $input): TestResponse
    {
        return $this->postJson("{$this->shop}/channels", $input + ['type' => 'whatsapp', 'name' => 'Sales', 'external_identifier' => '5551234567']);
    }

    /** @param  array<string, mixed>  $input */
    private function saveKey(array $input): TestResponse
    {
        return $this->putJson("{$this->shop}/secrets", $input + ['provider' => 'gemini']);
    }

    /** @param  list<TestResponse>  $responses */
    private function assertSecretIsNowhere(array $responses): void
    {
        foreach ($responses as $response) {
            $this->assertStringNotContainsString(self::SECRET, (string) $response->assertSuccessful()->getContent());
            $this->assertStringNotContainsString('encrypted_', (string) $response->getContent());
        }
        foreach (Schema::getTableListing(DB::getDatabaseName(), schemaQualified: false) as $table) {
            $this->assertStringNotContainsString(self::SECRET, (string) json_encode(DB::table($table)->get()), "Table {$table} holds the secret in plain text.");
        }
    }
}
