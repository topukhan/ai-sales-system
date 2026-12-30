<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeGemini;

/** A visitor of the shop's website, over its public addresses only. */
abstract class ChatWidgetTestCase extends ChatOrderTestCase
{
    protected const SITE = 'https://shop.example';

    protected Channel $website;

    protected string $token;

    protected int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->website = Channel::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'type' => 'website', 'name' => 'Website',
            'external_identifier' => 'web-a', 'status' => 'active', 'connection' => 'confirmed',
            'config_json' => ['allowed_addresses' => [self::SITE]],
        ]);
        $this->token = $this->newVisitor();
    }

    protected function fixedReplies(): void
    {
        config()->set('messaging.auto_reply', 'fixed');
    }

    protected function asksOnTheWebsite(): void
    {
        $this->gemini->plan(
            FakeGemini::calls($this->item(), ...$this->details()),
            FakeGemini::calls(['quoteOrder']),
            FakeGemini::reply(self::FILLER),
        );
        $this->say(['text' => 'I want to order'])->assertStatus(202);
    }

    protected function newVisitor(): string
    {
        $this->flushHeaders();

        return (string) $this->postJson('/widget/web-a/sessions', [], ['Origin' => self::SITE])->assertCreated()->json('token');
    }

    /** @param  array<string, mixed>  $body */
    protected function say(array $body): TestResponse
    {
        $this->travel(5)->seconds();

        return $this->visitor('POST', '/widget/web-a/messages', $body + ['client_id' => 'message-'.++$this->sent]);
    }

    /** @return array{chat: string, messages: list<array<string, mixed>>} */
    protected function messages(int $after = 0): array
    {
        return $this->visitor('GET', "/widget/web-a/messages?after={$after}")->assertOk()->json();
    }

    protected function seen(int $through): TestResponse
    {
        return $this->visitor('POST', '/widget/web-a/seen', ['through' => $through]);
    }

    /** @return array<string, mixed> */
    protected function newest(): array
    {
        $messages = $this->messages()['messages'];

        return (array) end($messages);
    }

    /** @return list<array{string, string}> */
    protected function shown(): array
    {
        return array_map(static fn (array $m): array => [$m['from'], $m['text']], $this->messages()['messages']);
    }

    /** @param  array<string, mixed>  $body */
    protected function visitor(string $method, string $uri, array $body = []): TestResponse
    {
        $this->flushHeaders();

        return $this->json($method, $uri, $body, ['Origin' => self::SITE, 'Authorization' => "Bearer {$this->token}"]);
    }
}
