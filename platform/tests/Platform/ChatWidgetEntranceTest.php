<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/** Who may use the chat of a shop's website: the address, the channel, the visitor and the limits. */
class ChatWidgetEntranceTest extends PlatformTestCase
{
    private const SITE = 'https://shop.example';

    protected function setUp(): void
    {
        parent::setUp();

        // Stand-ins for what a known visitor may ask, behind the same checks.
        foreach (['send' => 'post', 'read' => 'get'] as $group => $method) {
            Route::middleware("chat-visitor-{$group}")->{$method}("/widget/{publicId}/probe-{$group}",
                fn (Request $request) => response()->json(['visitor' => $request->attributes->get('visitor')->id]));
        }
    }

    public function test_a_listed_website_gets_a_token_and_only_its_hash_is_kept(): void
    {
        $channel = $this->website('a');

        $response = $this->openSession('a', self::SITE, ['tenant_id' => 999999, 'shop_id' => 999999])->assertCreated();

        $token = (string) $response->json('token');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $response->assertHeader('Access-Control-Allow-Origin', self::SITE)->assertHeader('Vary', 'Origin')
            ->assertHeaderMissing('Access-Control-Allow-Credentials')->assertHeaderMissing('Set-Cookie');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $visitor = ChannelIdentity::query()->where('channel_id', $channel->id)->sole();
        $this->assertSame(hash('sha256', $token), $visitor->external_user_id);
        $this->assertSame([(int) $channel->tenant_id, (int) $channel->shop_id], [(int) $visitor->tenant_id, (int) $visitor->shop_id]);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $visitor->expires_at->getTimestamp(), 60);
        $this->assertStringNotContainsString($token, (string) json_encode(DB::table('channel_identities')->get()));
    }

    public function test_the_browsers_question_before_a_request_is_answered_for_listed_websites_only(): void
    {
        $this->website('a');
        $before = $this->databaseChecksum();

        foreach (['sessions', 'probe-send'] as $path) {
            $this->preflight("/widget/a/{$path}", self::SITE)->assertNoContent()
                ->assertHeader('Access-Control-Allow-Origin', self::SITE)
                ->assertHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type')
                ->assertHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        }
        $this->preflight('/widget/a/sessions', 'https://evil.example')->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_another_spelling_of_the_id_is_no_widget_and_gets_no_fresh_limit(): void
    {
        $channel = $this->website('a');

        $this->openSession('A')->assertNotFound();
        $this->openSession('a ')->assertNotFound();
        $this->openSession('a')->assertCreated();
        $this->assertSame(1, ChannelIdentity::query()->where('channel_id', $channel->id)->count());
    }

    public function test_a_wrong_or_missing_address_is_refused_and_nothing_is_written(): void
    {
        $this->website('a');
        $this->website('b', ['https://other.example']);
        $before = $this->databaseChecksum();

        foreach ([null, 'null', 'https://evil.example', 'http://shop.example', 'https://shop.example.evil.example', 'https://other.example'] as $origin) {
            $this->openSession('a', $origin)->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');
        }
        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_a_switched_off_or_unknown_widget_writes_nothing(): void
    {
        $this->website('a')->update(['status' => 'inactive']);
        $before = $this->databaseChecksum();

        $this->openSession('a')->assertForbidden();
        $this->openSession('nobody')->assertNotFound();
        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_a_channel_of_another_type_is_not_a_widget(): void
    {
        $this->website('a')->update(['type' => 'messenger']);

        $this->openSession('a')->assertNotFound();
    }

    public function test_a_visitor_is_known_at_their_own_channel_until_the_token_ends(): void
    {
        $this->website('a');
        $this->website('b');
        $token = (string) $this->openSession('a')->json('token');
        $visitor = ChannelIdentity::query()->whereNotNull('expires_at')->sole();

        $this->ask('a', 'send', $token)->assertOk()->assertJson(['visitor' => $visitor->id]);
        $before = $this->databaseChecksum();

        $this->ask('b', 'send', $token)->assertNotFound();
        $this->ask('a', 'send', str_repeat('0', 64))->assertNotFound();
        $this->ask('a', 'send', null)->assertNotFound();
        $this->ask('a', 'read', hash('sha256', $token))->assertNotFound();
        $this->travel(31)->days();
        $this->ask('a', 'send', $token)->assertNotFound()->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->assertSame($before, $this->databaseChecksum());
    }

    public function test_one_address_cannot_open_visitors_without_end_and_others_go_on(): void
    {
        config()->set('rate_limits.chat_widget_sessions', 2);
        $this->website('a');
        $this->website('b');

        $this->openSession('a')->assertCreated();
        $this->openSession('a')->assertCreated();
        $this->openSession('a')->assertTooManyRequests()->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->assertSame(2, ChannelIdentity::query()->whereNotNull('expires_at')->count());

        $this->openSession('b')->assertCreated();
        $this->fromAddress('10.0.0.2')->openSession('a')->assertCreated();
    }

    public function test_each_widget_has_a_limit_for_all_addresses_together(): void
    {
        config()->set('rate_limits.chat_widget_sessions_total', 2);
        $this->website('a');
        $this->website('b');

        $this->fromAddress('10.0.0.1')->openSession('a')->assertCreated();
        $this->fromAddress('10.0.0.2')->openSession('a')->assertCreated();
        $this->fromAddress('10.0.0.3')->openSession('a')->assertTooManyRequests();
        $this->fromAddress('10.0.0.3')->openSession('b')->assertCreated();
    }

    public function test_messages_and_reading_are_limited_per_visitor_first(): void
    {
        config()->set(['rate_limits.chat_widget_messages' => 1, 'rate_limits.chat_widget_reads' => 1]);
        $this->website('a');
        $one = (string) $this->openSession('a')->json('token');
        $two = (string) $this->openSession('a')->json('token');

        foreach (['send', 'read'] as $kind) {
            $this->ask('a', $kind, $one)->assertOk();
            $this->ask('a', $kind, $one)->assertTooManyRequests();
            // Mobile customers often share an address.
            $this->ask('a', $kind, $two)->assertOk();
        }
    }

    public function test_new_tokens_do_not_escape_the_limit_of_an_address_or_use_up_the_widget(): void
    {
        config()->set(['rate_limits.chat_widget_messages_address' => 2, 'rate_limits.chat_widget_messages_total' => 3]);
        $this->website('a');
        $token = (string) $this->openSession('a')->json('token');

        $this->ask('a', 'send', 'x')->assertNotFound();
        $this->ask('a', 'send', 'y')->assertNotFound();
        foreach (['z', 'w', 'v'] as $guess) {
            $this->ask('a', 'send', $guess)->assertTooManyRequests();
        }
        // Refused requests did not count for the widget.
        $this->fromAddress('10.0.0.2')->ask('a', 'send', $token)->assertOk();
    }

    public function test_behind_a_proxy_visitors_are_told_apart_only_when_the_proxy_is_named(): void
    {
        config()->set('rate_limits.chat_widget_sessions', 1);
        $this->website('a');

        $this->openSession('a', headers: ['X-Forwarded-For' => '203.0.113.1'])->assertCreated();
        $this->openSession('a', headers: ['X-Forwarded-For' => '203.0.113.2'])->assertTooManyRequests();

        config()->set('security.trusted_proxies', '127.0.0.1');
        $this->openSession('a', headers: ['X-Forwarded-For' => '203.0.113.3'])->assertCreated();
        $this->openSession('a', headers: ['X-Forwarded-For' => '203.0.113.4'])->assertCreated();
        $this->openSession('a', headers: ['X-Forwarded-For' => '203.0.113.4'])->assertTooManyRequests();
    }

    public function test_a_switched_off_chat_says_so_to_a_listed_website_only(): void
    {
        $this->website('a')->update(['status' => 'inactive']);

        $this->preflight('/widget/a/sessions', self::SITE)->assertNoContent()->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->openSession('a')->assertForbidden()->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->openSession('a', 'https://evil.example')->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->preflight('/widget/a/sessions', 'https://evil.example')->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    /** @param  list<string>  $allowed */
    private function website(string $publicId, array $allowed = [self::SITE]): Channel
    {
        $shop = $this->seedTenantFixture("w{$publicId}");

        return Channel::query()->create([
            'tenant_id' => $shop['tenant']->id, 'shop_id' => $shop['shop']->id, 'type' => 'website', 'name' => 'Website',
            'external_identifier' => $publicId, 'status' => 'active', 'connection' => 'confirmed',
            'config_json' => ['allowed_addresses' => $allowed],
        ]);
    }

    private function fromAddress(string $address): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $address]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function openSession(string $publicId, ?string $origin = self::SITE, array $body = [], array $headers = []): TestResponse
    {
        $this->flushHeaders();

        return $this->postJson("/widget/{$publicId}/sessions", $body, $headers + ($origin === null ? [] : ['Origin' => $origin]));
    }

    private function ask(string $publicId, string $kind, ?string $token): TestResponse
    {
        $this->flushHeaders();
        $headers = ['Origin' => self::SITE] + ($token === null ? [] : ['Authorization' => "Bearer {$token}"]);

        return $this->json($kind === 'send' ? 'POST' : 'GET', "/widget/{$publicId}/probe-{$kind}", [], $headers);
    }

    private function preflight(string $path, string $origin): TestResponse
    {
        return $this->call('OPTIONS', $path, server: ['HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
    }
}
