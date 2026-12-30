<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Ai\Prompt\OrderFacts;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Tenancy\Models\ShopPolicy;
use Tests\Support\OrdersByAPerson;

/** The stage of a draft follows the draft, the quote and the order; nothing stores it. */
class DraftStageTest extends MessagingTestCase
{
    use OrdersByAPerson;

    public function test_the_form_and_the_model_are_told_the_same_stage_and_what_is_missing(): void
    {
        $this->stockProduct();
        ShopPolicy::query()->create(['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'policy_version' => 1, 'cod_enabled' => true, 'cod_fee' => '10.00']);
        $chat = $this->customerWrote('Amar ekta order chai');
        $this->setChat('human');
        $this->signIn($this->a['user'], $this->a['tenant']->id);
        $facts = fn (): array => app(OrderFacts::class)->for($this->a['tenant']->id, $this->a['shop']->id, $chat->id);

        $this->draft(['phone' => '', 'delivery_address' => ''], $chat)->assertOk()->assertJsonPath('stage', 'collecting_details');
        $this->assertSame(['collecting_details', ['phone', 'delivery_address']], [$facts()['order_stage'], $facts()['still_missing']]);

        // Whatever anyone says, the server makes no quote while something is missing.
        $this->quote(false, $chat)->assertUnprocessable();

        $this->draft([], $chat)->assertOk()->assertJsonPath('stage', 'ready_for_summary');
        $this->assertArrayNotHasKey('still_missing', $facts());

        $quote = $this->quote(false, $chat)->assertCreated();
        $this->getJson($this->chatUrl($chat).'/order-draft')->assertJsonPath('stage', 'waiting_for_yes');
        $this->assertSame('yes', $facts()['summary_waiting_for_a_yes']);

        $this->orderQuote((int) $quote->json('id'), $chat)->assertCreated();
        $this->getJson($this->chatUrl($chat).'/order-draft')->assertJsonPath('stage', 'ordered');
        $this->assertSame('ordered', $facts()['order_stage']);

        // A new product starts over, although an order exists.
        $this->draft([], $chat)->assertOk()->assertJsonPath('stage', 'ready_for_summary');

        // Taken out again without a new order: the earlier order does not make this one "ordered".
        $this->quote(false, $chat)->assertCreated();
        $this->draft(['items' => []], $chat)->assertOk()->assertJsonPath('stage', 'collecting_details');
    }

    private function customerWrote(string $text): Conversation
    {
        $this->messenger(self::says('ann', 'mid.'.Message::query()->count(), $text))->assertOk();

        return Conversation::query()->latest('id')->firstOrFail();
    }
}
