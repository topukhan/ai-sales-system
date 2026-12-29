<?php

declare(strict_types=1);

namespace Tests\Platform;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;

/** A wrong or missing server setting says so, and never takes effect. */
class MessagingSettingsTest extends MessagingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set(['webhooks.meta_app_secret' => self::APP_SECRET, 'webhooks.meta_verify_token' => 'fake-verify-token', 'meta.app_id' => '4242', 'meta.test_url' => null, 'assistant.gemini_test_url' => null]);
        DB::table('server_heartbeats')->insert(['name' => 'scheduler', 'seen_at' => now()]);
    }

    /** The first command somebody runs on a new server. */
    public function test_a_database_that_is_not_ready_is_explained_in_plain_words(): void
    {
        Schema::rename('server_heartbeats', 'server_heartbeats_gone');
        try {
            $this->artisan('messages:check')->expectsOutput('The database has no tables yet, or old ones. Run: php artisan migrate')->assertFailed();
        } finally {
            Schema::rename('server_heartbeats_gone', 'server_heartbeats');
        }

        $connection = (string) config('database.default');
        config()->set(['database.connections.gone' => ['port' => 1] + config("database.connections.{$connection}"), 'database.default' => 'gone']);
        $this->artisan('messages:check')->expectsOutput('The database cannot be reached. Check the DB_ settings, and whether the database server runs.')->assertFailed();
        config()->set('database.default', $connection);
    }

    public function test_the_defaults_are_complete_and_safe(): void
    {
        config()->set('messaging', array_map(static fn (): null => null, config('messaging')));

        $this->artisan('messages:check')
            ->expectsOutput('Automatic replies: off. Chats wait for a person.')
            ->expectsOutput('Quiet time before a reply: 6 seconds, at most 30.')
            ->expectsOutput('Webhook content is erased 7 days after processing, 30 days after it failed.')
            ->assertSuccessful();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wrongSettings(): array
    {
        return [
            'no app secret' => [['webhooks.meta_app_secret' => ''], 'META_APP_SECRET is not set. Every Messenger webhook is refused with 403.'],
            'no verify token' => [['webhooks.meta_verify_token' => null], 'META_VERIFY_TOKEN is not set. Meta cannot confirm the webhook address.'],
            'who answers' => [['messaging.auto_reply' => 'on'], 'AUTO_REPLY must be off, fixed or ai. Nobody is answered automatically.'],
            'no text' => [['messaging.auto_reply' => 'fixed', 'messaging.auto_reply_text' => ''], 'AUTO_REPLY is fixed, but AUTO_REPLY_TEXT is empty. Nobody is answered automatically.'],
            'no app ID' => [['meta.app_id' => null], 'META_APP_ID is not set. It is only known that an access token belongs to a page, not that it was made for your app and may send.'],
            'patience with Meta' => [['messaging.meta_timeout_seconds' => '60'], 'META_TIMEOUT_SECONDS must be a whole number from 2 to 30. 10 is used.'],
            'quiet time' => [['messaging.quiet_seconds' => '6s'], 'AUTO_REPLY_QUIET_SECONDS must be a whole number from 0 to 120. 6 is used.'],
            'retention' => [['messaging.keep_processed_days' => '-1'], 'MESSAGE_CONTENT_KEEP_DAYS must be a whole number from 0 to 90. 7 is used.'],
        ];
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('wrongSettings')]
    public function test_a_wrong_setting_is_named_by_the_check_and_once_an_hour_in_the_log(array $settings, string $message): void
    {
        config()->set($settings);
        $this->artisan('messages:check')->expectsOutput($message)->assertFailed();

        Log::spy();
        $this->runDueCommands();
        $this->runDueCommands();
        Log::shouldHaveReceived('warning')->with($message)->once();
    }

    public function test_a_stand_in_for_gemini_is_reported_and_has_no_effect_on_a_real_server(): void
    {
        config()->set('assistant.gemini_test_url', 'http://127.0.0.1:9001');
        $this->artisan('messages:check')->expectsOutput('GEMINI_TEST_URL is set. Nothing reaches the real Gemini.')->assertFailed();

        $this->app['env'] = 'production';
        $this->artisan('messages:check')
            ->expectsOutput('GEMINI_TEST_URL is ignored. It works only with APP_ENV=local or testing, and only for http://127.0.0.1 with a port.')->assertFailed();
    }

    public function test_a_refused_webhook_tells_the_operator_what_to_look_at(): void
    {
        Log::spy();
        $headers = ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad'];
        $this->call('POST', '/webhooks/messenger', [], [], [], $headers, '{}')->assertForbidden();
        $this->call('POST', '/webhooks/messenger', [], [], [], $headers, '{}')->assertForbidden();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'META_APP_SECRET is not the secret of that Meta app'))->once();

        config()->set('webhooks.meta_app_secret', null);
        $this->call('POST', '/webhooks/messenger', [], [], [], $headers, '{}')->assertForbidden();
        Log::shouldHaveReceived('warning')->with('META_APP_SECRET is not set, so every messenger webhook is refused.')->once();

        $this->get('/webhooks/messenger?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=x')->assertForbidden();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'the token there is not the one in META_VERIFY_TOKEN'))->once();

        config()->set('webhooks.meta_verify_token', '');
        $this->get('/webhooks/messenger?hub_mode=subscribe&hub_verify_token=&hub_challenge=x')->assertForbidden();
        Log::shouldHaveReceived('warning')->with('META_VERIFY_TOKEN is not set, so Meta cannot confirm the webhook address.')->once();
    }

    /** Copied from the example, an unused name is empty. It must not hide the older name that is filled in. */
    public function test_an_empty_name_does_not_hide_the_older_name(): void
    {
        $names = ['META_APP_SECRET' => '', 'MESSENGER_APP_SECRET' => 'fake-old-secret', 'META_VERIFY_TOKEN' => '', 'MESSENGER_VERIFY_TOKEN' => 'fake-old-token', 'WHATSAPP_APP_SECRET' => ''];
        $before = array_intersect_key($_SERVER, $names);
        try {
            array_walk($names, static fn (string $value, string $name) => $_SERVER[$name] = $value);
            $config = require config_path('webhooks.php');
        } finally {
            array_walk($names, static function (string $value, string $name) use ($before): void {
                unset($_SERVER[$name]);
                isset($before[$name]) && $_SERVER[$name] = $before[$name];
            });
        }

        $this->assertSame(['fake-old-secret', 'fake-old-token', 'fake-old-secret'], [$config['meta_app_secret'], $config['meta_verify_token'], $config['whatsapp_app_secret']]);
    }

    public function test_the_commands_exist_only_in_version_two(): void
    {
        $list = static fn (string $legacy): string => AppProcess::artisan(['list', '--raw'], ['APP_LEGACY_V1' => $legacy])->answer()['body'];

        $this->assertStringContainsString('messages:sweep', $list('false'));
        $this->assertStringNotContainsString('messages:', $list('true'));
    }

    public function test_every_setting_is_explained_in_the_example_file(): void
    {
        $lines = explode("\n", (string) file_get_contents(base_path('.env.example')));
        preg_match_all("/env\('([A-Z_]+)'/", (string) file_get_contents(config_path('messaging.php')), $used);

        foreach ([...$used[1], 'META_APP_ID', 'META_APP_SECRET', 'META_VERIFY_TOKEN', 'MESSENGER_GRAPH_VERSION', 'META_GRAPH_TEST_URL', 'GEMINI_TEST_URL', 'REDIS_TIMEOUT'] as $name) {
            $at = array_key_first(preg_grep("/^{$name}=/", $lines) ?: [-1 => '']);
            $this->assertGreaterThan(0, $at, "{$name} is missing in .env.example.");
            $this->assertStringStartsWith('# ', $lines[$at - 1], "{$name} is not explained in .env.example.");
        }
    }
}
