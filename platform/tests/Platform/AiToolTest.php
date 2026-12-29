<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Ai\AgentProfile;
use App\Application\Ai\ToolRunner;
use App\Application\Ai\Tools\AskMerchant;
use App\Application\Ai\Tools\RequestHumanHandoff;
use App\Domain\Ai\DTOs\ToolCall;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolCaller;
use App\Domain\Ai\Models\ToolCallRecord;
use App\Domain\Ai\Services\ForbiddenTools;
use App\Domain\Catalog\Models\Product;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\MerchantQuestion;

/** Every tool is plain code: here a person calls it, with no AI and automatic replies off. */
class AiToolTest extends MessagingTestCase
{
    public function test_the_sales_profile_offers_these_tools_and_each_is_covered_here(): void
    {
        $this->assertSame(['searchCatalog', 'getProductDetails', 'askMerchant', 'requestHumanHandoff', 'setOrderItem', 'setOrderDetail', 'quoteOrder', 'acceptQuote', 'startOrderChange', 'dropOrderChange', 'cancelPendingOrder', 'submitPaymentProof'], array_keys(AgentProfile::sales()->tools));
    }

    public function test_search_gives_code_name_price_availability_and_the_number_of_matches(): void
    {
        $this->a['source']->update(['authority_mode' => 'internal']);
        $cap = $this->product('Blue Cap', '120', 'C-1', 'out_of_stock');
        $free = $this->product('Red Cap', '0', 'C-2');
        $this->product('Hidden Cap', '5', 'C-3')->update(['is_active' => false]);

        $result = $this->tool('searchCatalog', ['words' => ['cap']]);

        $this->assertSame([true, 'found', 2], [$result->ok, $result->code, $result->data['total_matches']]);
        $this->assertSame([
            ['product_id' => $cap->id, 'code' => 'C-1', 'name' => 'Blue Cap', 'price' => '120.00', 'availability' => 'out_of_stock'],
            ['product_id' => $free->id, 'code' => 'C-2', 'name' => 'Red Cap', 'price' => 'price not set', 'availability' => 'in_stock'],
        ], $result->data['products']);
        $this->assertSame(['no_match', 0], [($none = $this->tool('searchCatalog', ['words' => ['kettle']]))->code, $none->data['total_matches']]);
    }

    public function test_details_of_a_product_and_the_same_refusal_for_what_is_not_of_this_shop(): void
    {
        $this->a['source']->update(['authority_mode' => 'internal']);
        $cap = $this->product('Cap', '0', 'C-1');
        $cap->update(['description' => 'Cotton.']);
        $other = $this->seedTenantFixture('other');

        $details = $this->tool('getProductDetails', ['product_id' => $cap->id]);

        $this->assertSame(['details', 'price not set', 'Cotton.'], [$details->code, $details->data['price'], $details->data['description']]);
        $this->assertEquals($this->tool('getProductDetails', ['product_id' => 999999999]), $foreign = $this->tool('getProductDetails', ['product_id' => $other['product']->id]));
        $this->assertSame([false, 'not_found', []], [$foreign->ok, $foreign->code, $foreign->data]);
    }

    public function test_a_person_can_record_a_question_for_the_shop_with_the_tool(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $chat = (int) Conversation::query()->sole()->id;
        $other = $this->seedTenantFixture('other');
        $foreign = new ToolContext($this->a['tenant']->id, $this->a['shop']->id, $other['conversation']->id, ToolCaller::Person);

        $this->assertSame('not_found', app(AskMerchant::class)->run($foreign, ['question' => 'Is it warm?'])->code);
        $this->assertSame('invalid_arguments', $this->tool('askMerchant', ['question' => '  '], $chat)->code);
        $this->assertSame('question_saved', $this->tool('askMerchant', ['question' => 'Is it warm?'], $chat)->code);
        $this->assertSame('already_open', $this->tool('askMerchant', ['question' => 'is it  WARM?'], $chat)->code);

        $this->assertSame([[$chat, 'Is it warm?', 'open']], MerchantQuestion::query()->toBase()->get()
            ->map(static fn (object $q): array => [(int) $q->conversation_id, $q->question, $q->state])->all());
    }

    public function test_a_person_can_hand_a_chat_over_with_the_tool(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $chat = (int) Conversation::query()->sole()->id;
        $other = $this->seedTenantFixture('other');

        // The server fills the context in. Should it ever name a chat of another shop, the tool still refuses.
        $context = new ToolContext($this->a['tenant']->id, $this->a['shop']->id, $other['conversation']->id, ToolCaller::Person);
        $this->assertSame('not_found', app(RequestHumanHandoff::class)->run($context, ['reason' => 'complaint'])->code);
        $this->assertSame('ai', $other['conversation']->fresh()->handling_mode);
        $this->assertSame('invalid_arguments', $this->tool('requestHumanHandoff', ['reason' => 'free text of anybody'], $chat)->code);
        $this->assertSame('handed_over', $this->tool('requestHumanHandoff', ['reason' => 'complaint'], $chat)->code);

        $this->assertSame(['human', 'complaint'], [$this->summary()[0], $this->chat()['conversation']['handoff_reason']]);
        $this->assertSame('merchant', HandoffEpisode::query()->sole()->triggered_by);
        $this->assertSame('already_with_person', $this->tool('requestHumanHandoff', ['reason' => 'complaint'], $chat)->code);
    }

    public function test_the_order_tools_work_in_a_turn_of_the_ai_only(): void
    {
        foreach (['setOrderItem' => ['product_id' => 1, 'quantity' => 1], 'setOrderDetail' => ['field' => 'name', 'value' => 'x'], 'quoteOrder' => [], 'acceptQuote' => [], 'startOrderChange' => ['order_id' => 1], 'dropOrderChange' => [], 'cancelPendingOrder' => ['order_id' => 1], 'submitPaymentProof' => ['reference' => '9A8B7C6D5E']] as $tool => $arguments) {
            $this->assertSame('use_the_order_form', $this->tool($tool, $arguments)->code, $tool);
        }
    }

    public function test_no_profile_lists_a_forbidden_tool_and_listing_one_does_not_help(): void
    {
        foreach (array_keys(config('assistant.profiles')) as $profile) {
            $this->assertSame('sales', $profile, 'A new profile has to be checked here too.');
            $this->assertSame([], array_intersect(array_keys(AgentProfile::sales()->tools), ForbiddenTools::NAMES));
        }
        config()->push('assistant.profiles.sales.tools', VerifyPaymentTool::class);

        $this->assertSame('tool_not_allowed', $this->tool('verifyPayment', [])->code);
    }

    public function test_a_call_is_recorded_with_ids_and_no_text(): void
    {
        $this->a['source']->update(['authority_mode' => 'internal']);
        $cap = $this->product('Cap', '10', 'C-1');

        $this->tool('searchCatalog', ['words' => ['cap', '01711000009']]);

        $row = (array) ToolCallRecord::query()->toBase()->sole();
        $this->assertSame(['searchCatalog', 'found', 'person', [$cap->id]], [$row['tool'], $row['code'], $row['caller'], json_decode($row['product_ids'])]);
        $this->assertSame(
            ['id', 'tenant_id', 'shop_id', 'conversation_id', 'turn_message_id', 'caller', 'tool', 'code', 'product_ids', 'duration_ms', 'created_at'],
            array_keys($row),
        );
        $this->assertStringNotContainsString('01711000009', (string) json_encode($row));
    }

    /** @param  array<string, mixed>  $arguments */
    private function tool(string $tool, array $arguments, ?int $conversationId = null): ToolResult
    {
        $context = new ToolContext($this->a['tenant']->id, $this->a['shop']->id, $conversationId, ToolCaller::Person);

        return app(ToolRunner::class)->run($context, AgentProfile::sales(), new ToolCall($tool, $arguments));
    }

    private function product(string $name, string $price, string $code, string $status = 'in_stock'): Product
    {
        $product = Product::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'name' => $name, 'price' => $price, 'sku' => $code,
        ]);
        $product->availabilityRecords()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'source_type' => 'status', 'status' => $status,
        ]);

        return $product;
    }
}
