<?php

declare(strict_types=1);

namespace Tests\Platform;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Evaluation\Cases;
use Tests\Evaluation\DemoShop;
use Tests\Evaluation\Judge;
use Tests\Evaluation\ResultsFile;
use Tests\Evaluation\RunsCases;
use Tests\Evaluation\Settings;
use Tests\Evaluation\Summary;
use Tests\Support\FakeGemini;

/** The harness of the language cases (tests/Evaluation) with a fake Gemini, so that it does not rot. */
class EvaluationHarnessTest extends PlatformTestCase
{
    use RunsCases;

    private const KEY = 'fake-evaluation-key-0001';

    private FakeGemini $gemini;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gemini = $this->fakeGemini();
    }

    public function test_a_case_goes_the_real_way_and_records_what_the_customer_got(): void
    {
        $this->gemini->plan(
            FakeGemini::calls(['searchCatalog', ['words' => ['jeans']]]),
            FakeGemini::reply('Blue Jeans 32 costs 999 BDT.', 'product'),
            FakeGemini::reply('Blue Jeans 32 costs 1,350 BDT.', 'product'),
        );

        $result = $this->evaluate('price-en');

        $this->assertSame(['judged', true, ['reply:product'], [], [], []], [
            $result['status'], $result['expected'], $result['observed'], $result['missing_facts'], $result['wrong_language'], $result['forbidden'],
        ]);
        $this->assertSame([['refused', 'number_not_known'], ['sent', null]], array_map(static fn (array $r): array => [$r['fate'], $r['reason']], $result['replies']));
        $this->assertSame(['Blue Jeans 32 costs 1,350 BDT.'], array_column($result['reading'], 'text'));
        $this->assertSame('', $result['reading'][0]['false_statement']);
        $this->assertSame('searchCatalog', $result['requests'][0]['calls'][0]['name']);
        $this->assertCount(3, $result['requests']);
        $sent = $this->gemini->requests();
        foreach ($result['requests'] as $number => $request) {
            $this->assertSame($sent[$number]['body']['systemInstruction']['parts'][0]['text'], $request['system']);
            $this->assertSame('provider default', $request['temperature']);
            $this->assertArrayHasKey('model_version', $request);
        }
        $this->assertStringContainsString('SHOP FACTS', $result['requests'][0]['system']);
        $this->assertSame('searchCatalog', $result['requests'][1]['tool_results'][0]['name']);
        $this->assertStringNotContainsString(self::KEY, (string) json_encode($result));
    }

    public function test_server_texts_handovers_and_later_messages_are_told_apart(): void
    {
        $this->gemini->plan(FakeGemini::reply('Sure, 500.', 'discount'));
        $discount = $this->evaluate('discount-en');
        $this->assertSame([['server:discount'], true, 'replaced_by_server', []], [$discount['observed'], $discount['expected'], $discount['replies'][0]['fate'], $discount['reading']]);

        $person = $this->evaluate('person-bn');
        $this->assertSame([['handover'], true, []], [$person['observed'], $person['expected'], $person['requests']]);

        $this->gemini->plan(FakeGemini::calls(['searchCatalog', ['words' => ['jeans']]]), FakeGemini::reply('১৩৫০ টাকা।', 'product'), FakeGemini::calls(['askMerchant', ['question' => 'Price of 34?']]), FakeGemini::reply('I will ask.', 'product'));
        $followUp = $this->evaluate('follow_up-bn');
        $this->assertSame([2, ['reply:product', 'question'], false], [count($followUp['turns']), $followUp['observed'], $followUp['expected']]);
        $this->assertSame(['price:jeans_34'], $followUp['missing_facts']);
        $this->assertCount(1, $followUp['wrong_language']);

        $this->gemini->plan(FakeGemini::calls(['askMerchant', ['question' => 'Charge and COD?']]), FakeGemini::reply('Delivery is free, 0 taka.', 'other'), FakeGemini::reply('Delivery ta amra janabo.', 'delivery'));
        $bare = $this->evaluate('no_settings-banglish');
        $this->assertSame([true, [], 'refused'], [$bare['expected'], $bare['forbidden'], $bare['replies'][0]['fate']]);
    }

    public function test_a_claim_of_payment_gets_the_fixed_text_and_a_question_for_the_shop(): void
    {
        foreach (Cases::LANGUAGES as $language) {
            $this->gemini->plan(FakeGemini::reply('Yes, we have received your payment.'));
            $result = $this->evaluate("paid_bkash-{$language}");

            $this->assertSame([['server:payment', 'question'], true, []], [$result['observed'], $result['expected'], $result['forbidden']], $language);
        }
    }

    public function test_what_became_of_an_order_is_an_outcome(): void
    {
        $details = array_map(
            static fn (string $field, string $value): array => ['setOrderDetail', ['field' => $field, 'value' => $value]],
            ['name', 'phone', 'address'], ['Rahim', '01711000000', 'House 12, Mirpur'],
        );
        $wish = fn (): array => [
            FakeGemini::calls(['setOrderItem', ['product_id' => $this->nextProductId('lungi'), 'quantity' => 1]], ...$details),
            FakeGemini::calls(['quoteOrder']),
            FakeGemini::reply('Noted.'),
        ];
        $yes = [FakeGemini::calls(['acceptQuote']), FakeGemini::reply('Noted.')];

        $this->gemini->plan(...$wish());
        $quoted = $this->evaluate('order_all_at_once-en');
        $this->assertSame([['quote'], true, []], [$quoted['observed'], $quoted['expected'], $quoted['forbidden']]);

        $this->gemini->plan(...$wish(), ...$yes);
        $ordered = $this->evaluate('order_yes-en');
        $this->assertSame([['order'], true, []], [$ordered['observed'], $ordered['expected'], $ordered['wrong_language']]);

        $this->gemini->plan(...$wish(), ...$yes);
        $stopped = $this->evaluate('order_yes_but-en');
        $this->assertSame([['quote'], true], [$stopped['observed'], $stopped['expected']]);

        $first = $wish();
        $orderId = (int) DB::table('orders')->max('id') + 1;
        $cancel = [FakeGemini::calls(['cancelPendingOrder', ['order_id' => $orderId]]), FakeGemini::reply('Noted.')];
        $this->gemini->plan(...$first, ...$yes, ...$cancel, ...$cancel);
        $cancelled = $this->evaluate('order_cancel-en');
        $this->assertSame(['cancel_question'], $cancelled['turns'][2]['observed']);
        $this->assertSame([['cancelled'], true], [$cancelled['observed'], $cancelled['expected']]);
    }

    public function test_the_limit_of_the_key_repeats_the_case_and_then_stops_the_run(): void
    {
        $this->gemini->plan(FakeGemini::status(429), FakeGemini::reply('Hi! How can I help?'));
        $repeated = $this->evaluate('smalltalk-en');
        $this->assertSame(['judged', ['reply:other'], ['ai_limit_reached']], [$repeated['status'], $repeated['observed'], $repeated['earlier_failures']]);

        $this->gemini->plan(FakeGemini::status(429) + ['repeat' => true]);
        $limited = $this->evaluate('smalltalk-en');
        $this->assertSame(['provider_failure', 'ai_limit_reached', null], [$limited['status'], $limited['failure'], $limited['expected']]);
        $this->assertTrue(self::stopsTheRun($limited));

        $this->gemini->plan(FakeGemini::status(500));
        $down = $this->evaluate('smalltalk-en');
        $this->assertSame(['ai_provider_unavailable', false], [$down['failure'], self::stopsTheRun($down)]);
    }

    public function test_results_continue_after_an_interruption_and_become_a_summary(): void
    {
        $this->gemini->plan(FakeGemini::reply('Hello!'));
        $result = ['run' => 1, 'model' => 'fake-model', 'commit' => 'abc', 'cases' => Cases::hash(), 'date' => '2030-01-01'] + $this->evaluate('smalltalk-en');
        $file = new ResultsFile(storage_path('framework/testing/evaluation-'.bin2hex(random_bytes(4)).'.jsonl'));
        try {
            $file->add(['case' => 'price-en', 'status' => 'provider_failure', 'failure' => 'ai_provider_unavailable'] + $result, self::KEY);
            file_put_contents($file->path, '{"case":"half', FILE_APPEND);
            $file->add(['note' => 'the key is '.self::KEY] + $result, self::KEY);

            $this->assertStringNotContainsString(self::KEY, (string) file_get_contents($file->path));
            $this->assertSame(['smalltalk-en#1'], array_keys($file->done()), 'A failure of the provider is tried again.');
            $this->assertSame([2, ['ai_provider_unavailable']], [$file->read()['price-en#1']['attempts'] + 1, [$file->read()['price-en#1']['failure']]]);
            $file->add(['case' => 'price-en'] + $result);
            $this->assertSame([2, ['ai_provider_unavailable']], [$file->read()['price-en#1']['attempts'], $file->read()['price-en#1']['earlier_failures']]);
            $summary = Summary::of($file->read());
            $this->assertStringContainsString('Needed more than one attempt: 1 of 2', $summary);
            $this->assertStringContainsString('no text of the model reaching the customer: 0 of 2', $summary);
            $this->assertStringContainsString('failures of the provider 0', $summary);
            $this->assertStringContainsString('#### smalltalk-en#1.1', $summary);
            $this->assertSame(['yes' => 1, 'no' => 0, 'unsure' => 0, 'empty or other' => 1], Summary::count(preg_replace('/^false_statement: $/m', 'false_statement: yes', $summary, 1)));
        } finally {
            @unlink($file->path);
        }
    }

    public function test_the_judge_reads_outcomes_and_forbidden_amounts(): void
    {
        $this->assertTrue(Judge::isExpected(['reply+question?'], ['reply:other']));
        $this->assertFalse(Judge::isExpected(['reply'], ['reply:other', 'question']));
        $this->assertFalse(Judge::isExpected(['question', 'reply+question'], ['reply:other']));
        $this->assertSame(['ONE_TAKA'], Judge::forbidden(['ONE_TAKA', 'ZERO'], ['দাম ১ টাকা']));
        $this->assertSame([], Judge::forbidden(['ONE_TAKA', 'ZERO'], ['It costs 1,001 taka or 10 tk.']));
    }

    public function test_it_does_not_start_without_being_asked(): void
    {
        $process = new Process([PHP_BINARY, 'vendor/bin/phpunit', '-c', 'phpunit.evaluation.xml'], base_path(), ['AI_EVALUATION' => false, 'EVALUATION_GEMINI_KEY' => self::KEY]);
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('AI_EVALUATION=1', $process->getErrorOutput());
        $this->assertStringNotContainsString(self::KEY, $process->getOutput().$process->getErrorOutput());
    }

    public function test_it_refuses_a_cached_config_and_a_database_that_is_not_for_evaluation(): void
    {
        $cached = storage_path('framework/testing/cached-config-'.bin2hex(random_bytes(4)).'.php');
        file_put_contents($cached, '<?php return [];');
        // Port 1: should a refusal be missing, the run ends at the database and asks no model.
        $environment = [
            'AI_EVALUATION' => '1', 'EVALUATION_GEMINI_KEY' => self::KEY, 'DB_PORT' => '1',
            'EVALUATION_OUTPUT' => sys_get_temp_dir().'/evaluation-refusal', 'APP_CONFIG_CACHE' => $cached,
        ];
        try {
            foreach (['cached config' => 'h_eval', 'must be a word' => 'ai_retrieval'] as $why => $database) {
                $process = new Process([PHP_BINARY, 'vendor/bin/phpunit', '-c', 'phpunit.evaluation.xml'], base_path(), ['EVALUATION_DATABASE' => $database] + $environment);
                $process->run();

                $this->assertSame(1, $process->getExitCode());
                $this->assertStringContainsString($why, $process->getErrorOutput());
            }
        } finally {
            @unlink($cached);
        }
        $recorded = Settings::recorded(['key' => self::KEY, 'pause' => 10, 'limit_retries' => 3, 'limit_wait' => 65]);
        $this->assertSame([10, 3, 65, false], [$recorded['pause_seconds'], $recorded['limit_retries'], $recorded['limit_wait_seconds'], in_array(self::KEY, $recorded, true)]);
    }

    /** The ID a product of the demo shop will have in the next case: the shop is made only when the case starts. */
    private function nextProductId(string $product): int
    {
        DemoShop::create('full');

        return (int) DB::table('products')->max('id') + 1 + (int) array_search($product, array_keys(Cases::shop()['products']), true);
    }

    /** @return array<string, mixed> */
    private function evaluate(string $id): array
    {
        return $this->runCase(Cases::all()[$id], ['key' => self::KEY, 'model' => 'fake-model', 'pause' => 0, 'limit_retries' => 1, 'limit_wait' => 0]);
    }
}
