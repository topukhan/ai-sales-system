<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\ShopPolicy;
use Tests\Support\FakeGemini;
use Tests\Support\FakeMeta;

/** What the AI of a shop is given: its key, its model, the facts of the shop and the recent messages. */
class AiShopTest extends AiTestCase
{
    public function test_the_model_is_told_what_is_set_and_what_is_not(): void
    {
        $this->customerSays('Delivery?');
        $facts = $this->facts(0);
        $this->assertSame(['not set', 'not set', 'not set', 'not set'], [$facts['delivery_areas'], $facts['cash_on_delivery'], $facts['free_delivery'], $facts['refund_policy']]);

        $shop = ['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id];
        DeliveryZone::query()->create($shop + ['name' => 'Dhaka', 'charge' => '60', 'is_active' => true]);
        DeliveryZone::query()->create($shop + ['name' => 'Old', 'charge' => '1', 'is_active' => false]);
        $policy = ShopPolicy::query()->create($shop + ['cod_enabled' => true, 'free_delivery_enabled' => true, 'refund_policy_text' => 'Exchange in 7 days.']);
        $this->customerSays('Delivery?', 2);

        $facts = $this->facts(1);
        $this->assertSame([['area' => 'Dhaka', 'delivery_charge' => '60.00']], $facts['delivery_areas']);
        $this->assertSame(['available' => 'yes', 'extra_fee' => 'not set'], $facts['cash_on_delivery']);
        $this->assertSame(['for_orders_from' => 'not set'], $facts['free_delivery']);
        $this->assertSame(['Exchange in 7 days.', 'Shop msg'], [$facts['refund_policy'], $facts['shop_name']]);

        $policy->update(['cod_enabled' => false, 'free_delivery_enabled' => false]);
        $this->customerSays('Delivery?', 3);
        $this->assertSame(['not offered', 'not offered'], [$this->facts(2)['cash_on_delivery'], $this->facts(2)['free_delivery']]);
    }

    public function test_the_model_sees_who_wrote_each_recent_message(): void
    {
        $this->gemini->plan(FakeGemini::reply('Hello!'));
        $this->customerSays('Hi');
        $this->setChat('human');
        $this->replyAsPerson('I am Rahim.');
        $this->setChat('ai');
        $this->customerSays('And now?', 2);

        $this->assertSame([
            ['role' => 'user', 'parts' => [['text' => 'Hi']]],
            ['role' => 'model', 'parts' => [['text' => 'Hello!'], ['text' => '[written by a person of the shop] I am Rahim.']]],
            ['role' => 'user', 'parts' => [['text' => 'And now?']]],
        ], $this->gemini->requests()[1]['body']['contents']);
    }

    public function test_a_reply_that_never_reached_the_customer_is_not_shown_as_said(): void
    {
        $this->meta->plan(FakeMeta::refuse(100));
        $this->gemini->plan(FakeGemini::reply('This one is refused by Facebook.'));
        $this->customerSays('Hi');
        $this->customerSays('And now?', 2);

        $this->assertStringNotContainsString('refused by Facebook', $this->gemini->requests()[1]['raw']);
    }

    public function test_without_a_key_a_new_chat_starts_with_a_person_and_nothing_leaves_the_server(): void
    {
        $this->saveKey('');
        // A key of the server, as version 1 has one, is not used.
        config()->set(['ai.provider' => 'gemini', 'ai.gemini.key' => 'fake-platform-key']);

        $this->customerSays('Price?');
        $this->customerSays('Hello?', 2);
        $this->timePasses();

        $this->assertSame([[], []], [$this->gemini->requests(), $this->meta->texts()]);
        $this->assertSame(['human', 'waiting_merchant', 'ai_key_missing'], $this->summary());
        $this->assertSame(0, HandoffEpisode::query()->count());
    }

    public function test_a_chat_of_the_ai_waits_for_a_person_when_the_key_goes_and_is_answered_when_it_comes_back(): void
    {
        $this->customerSays('Hi');
        $shop = "/merchant/shops/{$this->a['shop']->id}";
        $this->signIn($this->a['user'], $this->a['tenant']->id)->putJson("{$shop}/secrets", ['provider' => 'gemini', 'remove_api_key' => true])->assertOk();

        $this->customerSays('Price?', 2);

        $this->assertCount(1, $this->gemini->requests());
        $this->assertSame(['ai', 'waiting_merchant', 'ai_key_missing'], $this->summary());
        $this->assertCount(1, $this->meta->texts());

        $this->signIn($this->a['user'], $this->a['tenant']->id)->putJson("{$shop}/secrets", ['provider' => 'gemini', 'api_key' => 'fake-ai-key-0000000002'])->assertOk();
        $this->customerSays('Anybody?', 3);

        $this->assertSame([self::KEY, 'fake-ai-key-0000000002'], array_column($this->gemini->requests(), 'key'));
        $sent = (string) json_encode($this->gemini->requests()[1]['body']['contents']);
        $this->assertStringContainsString('Price?', $sent);
        $this->assertStringContainsString('Anybody?', $sent);
        $this->assertSame(['ai', 'open', null], $this->summary());
    }

    public function test_the_saved_model_is_asked_and_without_one_the_default(): void
    {
        $this->customerSays('Hi');
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->putJson("/merchant/shops/{$this->a['shop']->id}/secrets", ['provider' => 'gemini', 'model' => 'gemini-my-own'])->assertOk();
        $this->customerSays('Hi again', 2);

        $this->assertSame(
            ['/models/gemini-3.5-flash-lite:generateContent', '/models/gemini-my-own:generateContent'],
            array_column($this->gemini->requests(), 'target'),
        );
    }

    /** @return array<string, mixed> The facts in the prompt of a request. */
    private function facts(int $request): array
    {
        $system = $this->gemini->requests()[$request]['body']['systemInstruction']['parts'][0]['text'];

        return json_decode(substr($system, strpos($system, '{')), true, flags: JSON_THROW_ON_ERROR);
    }
}
