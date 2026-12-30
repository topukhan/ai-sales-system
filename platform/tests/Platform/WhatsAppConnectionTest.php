<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Models\Channel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMeta;
use Tests\Support\SendsWebhooks;

/** A number belongs to the shop whose token reaches it in its WhatsApp account, and Meta decides whether that is so. */
class WhatsAppConnectionTest extends ShopSetupTestCase
{
    use SendsWebhooks;

    private const NUMBER = '555000111';

    private const ACCOUNT = '700800900';

    private const TOKEN = 'fake-number-token-DO-NOT-SHOW-31';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set(['meta.app_id' => FakeMeta::APP_ID, 'webhooks.meta_app_secret' => self::APP_SECRET, 'webhooks.whatsapp_app_secret' => self::APP_SECRET]);
    }

    public function test_a_number_in_the_account_of_the_token_is_connected_and_receives(): void
    {
        $this->knowsNumber();

        $id = $this->connect()->assertCreated()->assertJsonPath('connection_label', 'Connected')->assertJsonPath('status', 'active')
            ->assertJsonPath('account_id', self::ACCOUNT)->json('id');

        [$check, $list, $subscription] = $this->meta->requests();
        $this->assertSame(['debug_token', self::TOKEN], [$check['path'], $check['query']['input_token']]);
        $this->assertSame(['GET', self::ACCOUNT.'/phone_numbers', self::TOKEN], [$list['method'], $list['path'], $list['token']]);
        $this->assertSame(['POST', self::ACCOUNT.'/subscribed_apps', self::TOKEN], [$subscription['method'], $subscription['path'], $subscription['token']]);
        $this->assertSame(hash_hmac('sha256', self::TOKEN, self::APP_SECRET), $subscription['query']['appsecret_proof']);
        $this->assertNotNull(Channel::query()->findOrFail($id)->subscribed_at);
        $this->inbound()->assertJsonPath('saved', 1);
    }

    public function test_a_number_further_down_the_list_of_the_account_is_found(): void
    {
        $this->meta->knowsAccount(self::ACCOUNT, ['11111', '22222', self::NUMBER], self::TOKEN, ['per_page' => 1]);

        $this->connect()->assertCreated()->assertJsonPath('connection', 'confirmed');
        $this->assertCount(3, $this->meta->requests('/phone_numbers'));
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, string, string}> What Meta knows, what is entered, where the answer is, what it says. */
    public static function refusals(): array
    {
        return [
            'a wrong token' => [[], ['access_token' => 'fake-token-of-nobody-000'], 'access_token', 'not valid'],
            'an expired token' => [['is_expired' => true], [], 'access_token', 'not valid'],
            'a token made for another app' => [['app_id' => '1'], [], 'access_token', 'another Meta app'],
            'a token without permission' => [['scopes' => ['whatsapp_business_management']], [], 'access_token', 'whatsapp_business_messaging'],
            'a number of another account' => [['numbers' => ['999999999']], [], 'external_identifier', 'not in this WhatsApp account'],
            'an account the token cannot reach' => [[], ['account_id' => '123123123'], 'account_id', 'cannot reach this WhatsApp account'],
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('refusals')]
    public function test_without_proof_of_control_nothing_is_saved(array $facts, array $input, string $field, string $words): void
    {
        $this->knowsNumber($facts);
        $before = $this->databaseChecksum();

        $answer = $this->connect($input)->assertUnprocessable();

        $this->assertStringContainsString($words, (string) $answer->json("errors.{$field}.0"));
        $this->assertStringNotContainsString(self::TOKEN, (string) $answer->getContent());
        $this->assertSame($before, $this->databaseChecksum());
        $this->inbound()->assertJsonPath('dropped_unknown', 1);
        $this->assertSame([], $this->meta->requests('/subscribed_apps'));
    }

    public function test_when_meta_cannot_be_asked_the_number_is_saved_but_off_until_a_later_check(): void
    {
        config()->set('meta.test_url', 'http://127.0.0.1:1');
        $answer = $this->connect()->assertCreated()->assertJsonPath('connection_label', 'Not connected')->assertJsonPath('status', 'inactive');
        $this->assertStringContainsString('could not be asked', $answer->json('problem'));
        $url = "{$this->shop}/channels/{$answer->json('id')}";

        $this->patchJson($url, ['status' => 'active'])->assertOk()->assertJsonPath('status', 'inactive');
        $this->inbound()->assertJsonPath('dropped_unknown', 1);

        config()->set('meta.test_url', $this->meta->url);
        $this->knowsNumber();
        $this->patchJson($url, ['name' => 'WA'])->assertOk()->assertJsonPath('connection', 'confirmed')->assertJsonPath('status', 'active');
        $this->inbound()->assertJsonPath('saved', 1);
    }

    public function test_a_number_without_token_or_account_stays_off_and_nobody_is_asked(): void
    {
        $this->knowsNumber();

        $without = $this->connect(['account_id' => ''])->assertCreated()->assertJsonPath('connection', 'unconfirmed')->assertJsonPath('status', 'inactive');
        $this->assertStringContainsString('WhatsApp account ID', $without->json('problem'));
        $this->connect(['access_token' => ''])->assertCreated()->assertJsonPath('connection', 'unconfirmed')->assertJsonPath('status', 'inactive');
        $this->assertSame([], $this->meta->requests());

        // Entering what was missing connects it.
        $this->patchJson("{$this->shop}/channels/{$without->json('id')}", ['account_id' => self::ACCOUNT])->assertOk()->assertJsonPath('connection', 'confirmed');
    }

    public function test_a_new_number_account_or_token_needs_a_new_check_and_a_wrong_one_changes_nothing(): void
    {
        $this->knowsNumber();
        $id = $this->connect()->json('id');
        $url = "{$this->shop}/channels/{$id}";
        $before = $this->databaseChecksum();

        $this->patchJson($url, ['external_identifier' => '999888777'])->assertUnprocessable()->assertJsonValidationErrorFor('external_identifier');
        $this->patchJson($url, ['account_id' => '123123123'])->assertUnprocessable()->assertJsonValidationErrorFor('account_id');
        $this->patchJson($url, ['access_token' => 'fake-token-of-nobody-000'])->assertUnprocessable()->assertJsonValidationErrorFor('access_token');
        $this->assertSame($before, $this->databaseChecksum());

        $asked = count($this->meta->requests());
        $this->patchJson($url, ['name' => 'Renamed', 'account_id' => self::ACCOUNT, 'external_identifier' => self::NUMBER])->assertOk();
        $this->assertCount($asked, $this->meta->requests());

        // A new account that does not answer switches the number off.
        config()->set('meta.test_url', 'http://127.0.0.1:1');
        $this->patchJson($url, ['account_id' => '123123123'])->assertOk()->assertJsonPath('connection', 'unconfirmed')->assertJsonPath('status', 'inactive');
        $this->assertContains('account_id', AuditLog::query()->latest('id')->firstOrFail()->metadata['changed_fields']);
    }

    public function test_a_number_that_another_shop_uses_cannot_be_connected_a_second_time(): void
    {
        $b = $this->seedTenantFixture('holder');
        $b['channel']->update(['type' => 'whatsapp', 'external_identifier' => self::NUMBER]);
        $this->knowsNumber();

        $answer = $this->connect()->assertUnprocessable()->assertJsonValidationErrorFor('external_identifier');

        $this->assertStringContainsString('This number is already connected', $answer->json('errors.external_identifier.0'));
        foreach (['holder', $b['channel']->name, 'SQL', 'Duplicate', self::TOKEN] as $hint) {
            $this->assertStringNotContainsString($hint, (string) $answer->getContent());
        }
        $this->assertSame(1, Channel::query()->where('external_identifier', self::NUMBER)->count());

        $b['channel']->update(['status' => 'inactive']);
        $this->connect()->assertCreated()->assertJsonPath('connection', 'confirmed');
    }

    public function test_an_account_that_does_not_send_its_events_says_so_and_saving_again_repairs_it(): void
    {
        $this->knowsNumber(['can_subscribe' => false]);
        $answer = $this->connect()->assertCreated()->assertJsonPath('connection', 'confirmed');
        $this->assertStringContainsString('Meta does not send the messages of this number to this server.', $answer->json('problem'));
        $this->assertStringContainsString('(Meta error 200)', $answer->json('problem'));

        $this->knowsNumber();
        $saved = $this->patchJson("{$this->shop}/channels/{$answer->json('id')}", ['name' => 'WA'])->assertOk();
        // Sending does not exist yet, and the merchant is told.
        $this->assertStringContainsString('cannot be sent over WhatsApp yet', $saved->json('problem'));
    }

    public function test_the_token_is_stored_encrypted_and_never_shown_or_logged(): void
    {
        $log = storage_path('framework/testing/numbers-'.getmypid().'.log');
        config()->set('logging.channels.numbers', ['driver' => 'single', 'path' => $log]);
        Log::setDefaultDriver('numbers');

        try {
            $this->knowsNumber(['is_expired' => true]);
            $answers = [$this->connect()];
            config()->set('meta.test_url', 'http://127.0.0.1:1');
            $answers[] = $this->connect();
            config()->set('meta.test_url', $this->meta->url);
            $this->knowsNumber(['can_subscribe' => false]);
            $answers[] = $this->patchJson("{$this->shop}/channels/{$answers[1]->json('id')}", ['name' => 'WA']);
            $answers[] = $this->setupPage();

            foreach ([...array_map(static fn (TestResponse $answer): string => (string) $answer->getContent(), $answers), (string) file_get_contents($log)] as $text) {
                $this->assertNotSame('', $text);
                foreach ([self::TOKEN, self::APP_SECRET, urlencode(FakeMeta::APP_ID.'|')] as $secret) {
                    $this->assertStringNotContainsString($secret, $text);
                }
            }
        } finally {
            is_file($log) && unlink($log);
        }
        $stored = (string) DB::table('channels')->where('external_identifier', self::NUMBER)->value('encrypted_credentials');
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::TOKEN, $stored);
    }

    public function test_staff_cannot_connect_a_number(): void
    {
        $this->knowsNumber();
        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff')->user;
        $this->signIn($staff, $this->a['tenant']->id);
        $before = $this->databaseChecksum();

        $this->connect()->assertForbidden();

        $this->assertSame($before, $this->databaseChecksum());
        $this->assertSame([], $this->meta->requests());
    }

    /** @param  array<string, mixed>  $facts */
    private function knowsNumber(array $facts = []): void
    {
        $this->meta->knowsAccount(self::ACCOUNT, $facts['numbers'] ?? [self::NUMBER], self::TOKEN, $facts);
    }

    private function inbound(): TestResponse
    {
        static $sent = 0;
        $message = ['from' => '8801700000000', 'id' => 'wamid.'.++$sent, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => 'Hi']];

        return $this->webhook('whatsapp', ['entry' => [['changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::NUMBER], 'messages' => [$message],
        ]]]]]]);
    }

    /** @param  array<string, mixed>  $input */
    private function connect(array $input = []): TestResponse
    {
        return $this->postJson("{$this->shop}/channels", $input + [
            'type' => 'whatsapp', 'name' => 'WA', 'external_identifier' => self::NUMBER, 'account_id' => self::ACCOUNT, 'access_token' => self::TOKEN,
        ]);
    }
}
