<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use Illuminate\Testing\TestResponse;

/** The website chat is set up in the app: the server names it, and only listed addresses may use it. */
class WebsiteSetupTest extends ShopSetupTestCase
{
    public function test_the_server_makes_the_public_id_and_gives_the_code_to_copy(): void
    {
        $channel = $this->add(['external_identifier' => 'chosen-by-browser', 'allowed_addresses' => ['https://Shop.example/', 'https://shop.example:443', 'http://localhost:8080']])
            ->assertCreated()
            ->assertJsonPath('connection', 'confirmed')->assertJsonPath('status', 'active')->assertJsonPath('problem', null)
            ->assertJsonPath('allowed_addresses', ['https://shop.example', 'http://localhost:8080']);

        $id = (string) $channel->json('external_identifier');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $id);
        $this->assertSame('<script src="'.url('/chat-widget.js').'" data-widget="'.$id.'" async></script>', $channel->json('embed_code'));
        $this->assertAudited('channel.created', 'channel', (int) $channel->json('id'), ['type', 'name', 'external_identifier', 'status', 'connection', 'allowed_addresses']);
        $this->postJson("/widget/{$id}/sessions", [], ['Origin' => 'https://shop.example'])->assertCreated();
        $this->assertNotSame($id, $this->add()->json('external_identifier'));
    }

    public function test_the_addresses_change_and_the_public_id_does_not(): void
    {
        $channel = $this->add(['allowed_addresses' => ['https://shop.example']])->assertCreated();

        $this->patchJson("{$this->shop}/channels/{$channel->json('id')}", ['external_identifier' => 'other', 'allowed_addresses' => ['https://new.example']])
            ->assertOk()->assertJsonPath('external_identifier', $channel->json('external_identifier'))
            ->assertJsonPath('allowed_addresses', ['https://new.example']);
        $this->assertAudited('channel.updated', 'channel', (int) $channel->json('id'), ['allowed_addresses']);

        // A change of something else keeps them.
        $this->patchJson("{$this->shop}/channels/{$channel->json('id')}", ['status' => 'inactive'])
            ->assertOk()->assertJsonPath('allowed_addresses', ['https://new.example']);
    }

    public function test_an_address_that_is_no_website_address_is_refused(): void
    {
        foreach (['shop.example', 'http://shop.example', 'https://shop.example/page', 'https://*.example'] as $address) {
            $this->add(['allowed_addresses' => ['https://ok.example', $address]])
                ->assertUnprocessable()->assertJsonValidationErrors(['allowed_addresses' => $address]);
        }
        $this->assertSame(0, Channel::query()->where('type', 'website')->count());
    }

    public function test_staff_may_not_set_up_the_website_chat(): void
    {
        $id = $this->add()->json('id');
        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff')->user;
        $this->signIn($staff, $this->a['tenant']->id);

        $this->add()->assertForbidden();
        $this->patchJson("{$this->shop}/channels/{$id}", ['allowed_addresses' => ['https://evil.example']])->assertForbidden();
    }

    public function test_a_shop_with_only_a_website_is_not_told_that_a_page_is_missing(): void
    {
        $this->patchJson("{$this->shop}/channels/{$this->a['channel']->id}", ['status' => 'inactive'])->assertOk();
        $id = $this->add()->json('id');

        $this->assertFalse($this->statusRow('channel')['is_missing']);
        // Nobody can use a chat that no address may open.
        $this->assertTrue($this->statusRow('channel_connection')['is_missing']);
        $this->assertNotNull($this->setupPage()->json('channels.1.problem'));

        $this->patchJson("{$this->shop}/channels/{$id}", ['allowed_addresses' => ['https://shop.example']])->assertOk();
        $this->assertFalse($this->statusRow('channel_connection')['is_missing']);
    }

    public function test_the_server_check_names_the_trusted_proxies(): void
    {
        $this->artisan('messages:check')->expectsOutputToContain('Trusted proxies: none.');

        config()->set('security.trusted_proxies', '10.0.0.1');
        $this->artisan('messages:check')->expectsOutputToContain('Trusted proxies: 10.0.0.1');
    }

    /** @param  array<string, mixed>  $data */
    private function add(array $data = []): TestResponse
    {
        return $this->postJson("{$this->shop}/channels", $data + ['type' => 'website', 'name' => 'Website']);
    }
}
