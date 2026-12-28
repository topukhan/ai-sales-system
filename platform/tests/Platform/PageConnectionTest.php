<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMeta;
use Tests\Support\SendsWebhooks;

/** A page belongs to the shop that has a valid token of it, and Meta decides whether that is so. */
class PageConnectionTest extends ShopSetupTestCase
{
    use SendsWebhooks;

    private const PAGE = '100200300';

    private const TOKEN = 'fake-page-token-DO-NOT-SHOW-77';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set(['meta.app_id' => FakeMeta::APP_ID, 'webhooks.meta_app_secret' => self::APP_SECRET]);
    }

    public function test_a_page_with_its_own_token_is_connected_and_receives(): void
    {
        $this->meta->knowsPage(self::PAGE, self::TOKEN);

        $this->connect()->assertCreated()->assertJsonPath('connection_label', 'Connected')->assertJsonPath('status', 'active')->assertJsonPath('problem', null);

        [$check, $subscription] = $this->meta->requests();
        $this->assertSame(['debug_token', self::TOKEN, 'v25.0'], [$check['path'], $check['query']['input_token'], $check['version']]);
        $this->assertSame(['POST', self::PAGE.'/subscribed_apps', self::TOKEN], [$subscription['method'], $subscription['path'], $subscription['token']]);
        $this->assertSame('messages,messaging_postbacks,message_echoes,message_deliveries,message_reads,messaging_referrals', $subscription['body']['subscribed_fields']);
        $this->assertSame(hash_hmac('sha256', self::TOKEN, self::APP_SECRET), $subscription['query']['appsecret_proof']);
        $this->webhook('messenger', self::page(self::PAGE, self::says('ann', 'mid.1')))->assertJsonPath('saved', 1);
    }

    /** @return array<string, array{array<string, mixed>, string}> What Meta knows about the token, and what the merchant reads. */
    public static function wrongTokens(): array
    {
        return [
            'of another page' => [['page' => '999888777'], 'another page than this page ID'],
            'expired' => [['is_expired' => true], 'not valid'],
            'of a person' => [['type' => 'USER'], 'not the access token of a page'],
            'made for another app' => [['app_id' => '1'], 'another Meta app'],
            'not allowed to send' => [['scopes' => ['pages_show_list']], 'no permission to send messages'],
        ];
    }

    /** @param  array<string, mixed>  $facts */
    #[DataProvider('wrongTokens')]
    public function test_a_token_that_does_not_prove_control_of_the_page_is_refused(array $facts, string $words): void
    {
        $this->meta->knowsPage(self::PAGE, self::TOKEN, $facts);
        $before = $this->databaseChecksum();

        $answer = $this->connect()->assertUnprocessable();

        $this->assertStringContainsString($words, (string) $answer->json('errors.access_token.0'));
        $this->assertStringNotContainsString(self::TOKEN, (string) $answer->getContent());
        $this->assertSame($before, $this->databaseChecksum());
        $this->webhook('messenger', self::page(self::PAGE, self::says('ann', 'mid.1')))->assertJsonPath('dropped_unknown', 1);
        $this->assertSame([], $this->meta->requests('/subscribed_apps'));
    }

    /** Without the ID of our app Meta can only be asked which page a token is. */
    public function test_without_an_app_id_the_token_is_asked_for_its_page(): void
    {
        config()->set('meta.app_id', null);
        $this->meta->knowsPage('999888777', self::TOKEN);
        $this->connect()->assertUnprocessable()->assertJsonValidationErrorFor('access_token');

        $this->meta->knowsPage(self::PAGE, self::TOKEN);
        $this->connect()->assertCreated()->assertJsonPath('connection', 'confirmed');
        $this->assertSame([], $this->meta->requests('debug_token'));
    }

    public function test_wrong_settings_of_the_server_are_not_blamed_on_the_merchant(): void
    {
        $this->meta->knowsPage(self::PAGE, self::TOKEN, ['secret' => 'the-real-secret']);
        $answer = $this->connect()->assertUnprocessable();
        $this->assertStringContainsString('META_APP_SECRET of this server is wrong', $answer->json('errors.access_token.0'));

        $this->meta->knowsPage(self::PAGE, self::TOKEN, ['secret' => self::APP_SECRET]);
        $this->connect()->assertCreated()->assertJsonPath('connection', 'confirmed');
    }

    public function test_when_meta_cannot_be_asked_the_page_is_saved_but_off_until_a_later_check(): void
    {
        config()->set('meta.test_url', 'http://127.0.0.1:1');
        $answer = $this->connect()->assertCreated()->assertJsonPath('connection_label', 'Not connected')->assertJsonPath('status', 'inactive');
        $this->assertStringContainsString('could not be asked', $answer->json('problem'));
        $url = "{$this->shop}/channels/{$answer->json('id')}";

        // Wanting it is not enough.
        $this->patchJson($url, ['status' => 'active'])->assertOk()->assertJsonPath('status', 'inactive');
        $this->webhook('messenger', self::page(self::PAGE, self::says('ann', 'mid.1')))->assertJsonPath('dropped_unknown', 1);

        // Saving again asks again.
        config()->set('meta.test_url', $this->meta->url);
        $this->meta->knowsPage(self::PAGE, self::TOKEN);
        $this->patchJson($url, ['name' => 'Page'])->assertOk()->assertJsonPath('connection', 'confirmed')->assertJsonPath('status', 'active');
        $this->webhook('messenger', self::page(self::PAGE, self::says('ann', 'mid.1')))->assertJsonPath('saved', 1);
    }

    public function test_a_page_without_a_token_or_after_its_removal_is_not_connected(): void
    {
        $this->meta->knowsPage(self::PAGE, self::TOKEN);
        $this->connect(['access_token' => ''])->assertCreated()->assertJsonPath('connection', 'unconfirmed')->assertJsonPath('status', 'inactive');
        $id = $this->connect()->assertCreated()->json('id');

        $this->patchJson("{$this->shop}/channels/{$id}", ['remove_access_token' => true, 'status' => 'active'])->assertOk()
            ->assertJsonPath('connection', 'unconfirmed')->assertJsonPath('status', 'inactive');
        $this->webhook('messenger', self::page(self::PAGE, self::says('ann', 'mid.1')))->assertJsonPath('dropped_unknown', 1);
    }

    public function test_a_new_page_id_or_token_needs_a_new_check_and_a_wrong_one_changes_nothing(): void
    {
        $this->meta->knowsPage(self::PAGE, self::TOKEN);
        $id = $this->connect()->json('id');
        $before = $this->databaseChecksum();

        foreach ([['external_identifier' => '999888777'], ['access_token' => 'fake-token-of-nobody-000']] as $change) {
            $this->patchJson("{$this->shop}/channels/{$id}", $change)->assertUnprocessable()->assertJsonValidationErrorFor('access_token');
        }
        $this->assertSame($before, $this->databaseChecksum());

        // Other changes ask nobody.
        $asked = count($this->meta->requests());
        $this->patchJson("{$this->shop}/channels/{$id}", ['name' => 'Renamed', 'external_identifier' => self::PAGE])->assertOk();
        $this->assertCount($asked, $this->meta->requests());
    }

    public function test_a_page_that_another_business_uses_cannot_be_connected_a_second_time(): void
    {
        $b = $this->seedTenantFixture('holder');
        $b['channel']->update(['external_identifier' => self::PAGE]);

        // Only entering the ID takes nothing away from anybody.
        $claim = $this->connect(['access_token' => ''])->assertCreated()->json('id');
        $this->webhook('messenger', self::page(self::PAGE, self::says('ann', 'mid.1')))->assertJsonPath('saved', 1);
        $this->assertSame((int) $b['tenant']->id, (int) WebhookEvent::query()->sole()->tenant_id);

        $this->meta->knowsPage(self::PAGE, self::TOKEN);
        $answer = $this->patchJson("{$this->shop}/channels/{$claim}", ['access_token' => self::TOKEN])->assertUnprocessable()->assertJsonValidationErrorFor('external_identifier');
        foreach (['holder', $b['channel']->name, 'SQL', 'Duplicate', self::TOKEN] as $hint) {
            $this->assertStringNotContainsString($hint, (string) $answer->getContent());
        }

        // Once the other one lets it go, it can be connected here.
        $b['channel']->update(['status' => 'inactive']);
        $this->patchJson("{$this->shop}/channels/{$claim}", ['access_token' => self::TOKEN])->assertOk()->assertJsonPath('connection', 'confirmed');
        $this->webhook('messenger', self::page(self::PAGE, self::says('ann', 'mid.2')))->assertJsonPath('saved', 1);
        $this->assertSame((int) $this->a['tenant']->id, (int) WebhookEvent::query()->latest('id')->first()->tenant_id);
    }

    public function test_a_page_whose_events_do_not_come_says_so_and_saving_again_repairs_it(): void
    {
        $this->meta->knowsPage(self::PAGE, self::TOKEN, ['can_subscribe' => false]);
        $answer = $this->connect()->assertCreated()->assertJsonPath('connection', 'confirmed');
        $this->assertStringContainsString('Meta does not send the messages of this page to this server.', $answer->json('problem'));
        $this->assertStringContainsString('(Meta error 200)', $answer->json('problem'));
        $this->assertTrue($this->statusRow('channel_connection')['is_missing']);
        config()->set(['webhooks.meta_verify_token' => 'fake', 'meta.test_url' => $this->meta->url]);
        $this->artisan('messages:check')->expectsOutputToContain('messenger '.self::PAGE)->assertFailed();

        $this->meta->knowsPage(self::PAGE, self::TOKEN);
        $this->patchJson("{$this->shop}/channels/{$answer->json('id')}", ['name' => 'Page'])->assertOk()->assertJsonPath('problem', null);
        $this->assertFalse($this->statusRow('channel_connection')['is_missing']);
    }

    public function test_whatsapp_stays_unconfirmed(): void
    {
        $id = $this->postJson("{$this->shop}/channels", ['type' => 'whatsapp', 'name' => 'W', 'external_identifier' => '5551234567', 'access_token' => self::TOKEN])
            ->assertCreated()->assertJsonPath('connection', 'unconfirmed')->assertJsonPath('status', 'inactive')->json('id');

        $this->patchJson("{$this->shop}/channels/{$id}", ['status' => 'active'])->assertOk()->assertJsonPath('status', 'inactive');
        $this->assertSame([], $this->meta->requests());
    }

    public function test_neither_the_answers_nor_the_log_repeat_the_token(): void
    {
        $log = storage_path('framework/testing/connection-'.getmypid().'.log');
        config()->set('logging.channels.connection', ['driver' => 'single', 'path' => $log]);
        Log::setDefaultDriver('connection');

        try {
            $this->meta->knowsPage(self::PAGE, self::TOKEN, ['is_expired' => true]);
            $answers = [$this->connect()];
            config()->set('meta.app_id', null);
            $answers[] = $this->connect();
            config()->set('meta.test_url', 'http://127.0.0.1:1');
            $answers[] = $this->connect();
            $answers[] = $this->setupPage();

            foreach ([...array_map(static fn (TestResponse $answer): string => (string) $answer->getContent(), $answers), (string) file_get_contents($log)] as $text) {
                $this->assertNotSame('', $text);
                foreach ([self::TOKEN, self::APP_SECRET, urlencode(FakeMeta::APP_ID.'|')] as $secret) {
                    $this->assertStringNotContainsString($secret, $text);
                }
            }
            $this->assertStringContainsString('no_connection', (string) file_get_contents($log));
        } finally {
            is_file($log) && unlink($log);
        }
        $this->assertSame(1, Channel::query()->where('external_identifier', self::PAGE)->count());
    }

    /** @param  array<string, mixed>  $input */
    private function connect(array $input = []): TestResponse
    {
        return $this->postJson("{$this->shop}/channels", $input + ['type' => 'messenger', 'name' => 'Page', 'external_identifier' => self::PAGE, 'access_token' => self::TOKEN]);
    }
}
