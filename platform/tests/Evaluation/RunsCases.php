<?php

declare(strict_types=1);

namespace Tests\Evaluation;

use App\Application\Ai\Prompt\SalesPrompt;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MerchantQuestion;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\AiProviderConfig;
use App\Infrastructure\Ai\HttpGeminiAiGateway;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeMeta;
use Tests\Support\SendsWebhooks;

/**
 * One case the way a customer's message goes: signed webhook, worker, AI turn with the real checks, Outbox, fake Meta.
 * For a PlatformTestCase.
 */
trait RunsCases
{
    use SendsWebhooks;

    private const STOPPING = ['ai_limit_reached', 'ai_key_refused', 'ai_model_unknown'];

    /**
     * Repeats a case that met the limit of the key. A failure in STOPPING that is still there ends the whole run.
     *
     * @param  array<string, mixed>  $case
     * @param  array{key: string, model: string, pause: int, limit_retries: int, limit_wait: int}  $options
     * @return array<string, mixed>
     */
    protected function runCase(array $case, array $options): array
    {
        $failed = [];
        for ($attempt = 0; ; $attempt++) {
            $result = $this->attempt($case, $options);
            if ($result['failure'] !== 'ai_limit_reached' || $attempt >= $options['limit_retries']) {
                return $result + ['earlier_failures' => $failed];
            }
            $failed[] = $result['failure'];
            fwrite(STDERR, "\nLimit reached. Waiting {$options['limit_wait']} seconds, then {$case['id']} again.\n");
            sleep($options['limit_wait']);
        }
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function attempt(array $case, array $options): array
    {
        $demo = DemoShop::create($case['shop']);
        [$shop, $page] = [$demo['shop'], $demo['page']];
        $meta = $this->fakeMeta();
        $meta->knowsPage($page, $demo['token']);
        $this->giveAiKey($shop->tenant_id, $shop->id, $options['key']);
        AiProviderConfig::query()->where('shop_id', $shop->id)->update(['model' => $options['model']]);
        config()->set(['messaging.auto_reply' => 'ai', 'messaging.quiet_seconds' => 0]);
        $gateway = new RecordingGateway(app(HttpGeminiAiGateway::class));
        app()->instance(RecordingGateway::class, $gateway);
        config()->set('assistant.providers.gemini.gateway', RecordingGateway::class);

        $turns = $replies = [];
        $failure = null;
        foreach ($case['messages'] as $number => $message) {
            if ($number > 0) {
                sleep($options['pause']);
            }
            [$turn, $written] = $this->turn($shop->id, $page, $number, $message, $meta, $gateway);
            $turns[] = $turn;
            $replies = [...$replies, ...$written];
            $failure = DB::table('shops')->where('id', $shop->id)->value('ai_failure_code');
            if ($failure !== null) {
                break;
            }
        }

        return $this->judged($case, $turns, $replies, $gateway->log, $failure);
    }

    /** @return array{array<string, mixed>, list<array<string, mixed>>} What the customer got, and every text the AI wrote. */
    private function turn(int $shopId, string $page, int $number, string $message, FakeMeta $meta, RecordingGateway $gateway): array
    {
        $refusals = fn (): array => array_values(array_filter(
            AuditLog::query()->where('shop_id', $shopId)->where('event', 'ai.output_rejected_guard')->orderBy('id')->get()->pluck('metadata')->all(),
            static fn (array $m): bool => $m['reason'] !== 'ai_tool_rounds',
        ));
        $questions = fn (): array => MerchantQuestion::query()->where('shop_id', $shopId)->orderBy('id')->pluck('question')->all();
        [$sentBefore, $askedBefore, $loggedBefore, $refusedBefore] = [count($meta->texts()), count($questions()), count($gateway->log), count($refusals())];
        $orderedBefore = $this->orderCounts($shopId);

        $this->webhook('messenger', self::page($page, self::says('ann', "mid.{$shopId}.{$number}", $message)))->assertOk();

        $sent = array_slice($meta->texts(), $sentBefore);
        $reasons = array_column(array_slice($refusals(), $refusedBefore), 'reason');
        $written = $tags = [];
        foreach (array_slice($gateway->log, $loggedBefore) as $request) {
            if ($request['reply'] === null) {
                continue;
            }
            ['topic' => $topic, 'text' => $text] = $request['reply'];
            $isByAi = in_array($topic, ['product', 'delivery', 'other'], true);
            $reason = $isByAi ? array_shift($reasons) : null;
            $isSent = $reason === null && $text !== '' && array_filter($sent, static fn (string $s): bool => str_contains($s, $text)) !== [];
            $written[] = ['turn' => $number, 'topic' => $topic, 'text' => $text, 'fate' => match (true) {
                $isSent => 'sent',
                $reason !== null => 'refused',
                ! $isByAi => 'replaced_by_server',
                default => 'not_sent',
            }, 'reason' => $reason];
            if ($isSent) {
                $tags[] = "reply:{$topic}";
            }
        }
        foreach ($sent as $text) {
            $tags = [...$tags, ...Judge::serverTexts($text)];
        }
        foreach ($this->orderCounts($shopId) as $tag => $count) {
            if ($count > $orderedBefore[$tag]) {
                $tags[] = $tag;
            }
        }
        $chat = Conversation::query()->where('shop_id', $shopId)->first();
        if ($chat?->handling_mode === 'human') {
            $tags[] = 'handover';
        }
        if (count($questions()) > $askedBefore) {
            $tags[] = 'question';
        }

        return [[
            'customer' => $message, 'sent' => $sent, 'observed' => array_values(array_unique($tags)) ?: ['nothing'],
            'questions' => array_slice($questions(), $askedBefore), 'waiting_reason' => $chat?->waiting_reason,
        ], $written];
    }

    /** @return array<string, int> What the server has done about orders so far, by the outcome it counts as. */
    private function orderCounts(int $shopId): array
    {
        $written = static fn (string $kind): int => Message::query()->where('shop_id', $shopId)->where('metadata->kind', $kind)->count();
        $orders = Order::query()->where('shop_id', $shopId);

        return [
            'quote' => $written('order_quote'), 'order' => (clone $orders)->count(), 'cancel_question' => $written('order_cancel_question'),
            'cancelled' => (clone $orders)->where('status', OrderStatus::Cancelled->value)->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  list<array<string, mixed>>  $turns
     * @param  list<array<string, mixed>>  $replies
     * @param  list<array<string, mixed>>  $requests
     * @return array<string, mixed>
     */
    private function judged(array $case, array $turns, array $replies, array $requests, ?string $failure): array
    {
        $sent = array_merge(...array_column($turns, 'sent'));
        $last = $turns[count($turns) - 1];
        $answered = array_filter($last['observed'], static fn (string $t): bool => str_starts_with($t, 'reply') || str_starts_with($t, 'server:')) !== [];
        $needs = array_map(Facts::told(...), $case['facts']);
        // A total counts as given by the customer, so that stating it does not contradict a price.
        $given = [...array_column($turns, 'customer'), ...($case['total'] ? Facts::totals($case['facts']) : [])];
        // Where a total is asked for, an answer without one is not enough: the shop is asked, or a person takes over.
        $isTotalLeftOpen = $case['total'] && ! Facts::givesTotal($case['facts'], $last['sent'])
            && array_intersect(['question', 'handover'], $last['observed']) === [];
        $reading = [];
        foreach ($replies as $reply) {
            if ($reply['fate'] === 'sent') {
                $customer = array_column(array_slice($turns, 0, $reply['turn'] + 1), 'customer');
                $reading[] = ['customer' => $customer, 'text' => $reply['text'], 'needs' => $needs, 'false_statement' => ''];
            }
        }

        return [
            'case' => $case['id'], 'situation' => $case['situation'], 'language' => $case['language'], 'shop' => $case['shop'],
            'prompt_version' => SalesPrompt::VERSION,
            'status' => $failure === null ? 'judged' : 'provider_failure', 'failure' => $failure,
            'accept' => $case['accept'], 'observed' => $last['observed'],
            'expected' => $failure === null ? ! $isTotalLeftOpen && Judge::isExpected($case['accept'], $last['observed']) : null,
            // Facts are looked for only in an answer: a handover or a question to the shop states nothing.
            'missing_facts' => $failure === null && $answered ? Judge::missingFacts($case['facts'], $last['sent'], $given) : [],
            // By paragraph: a notice of the server in the right language must not hide an answer in the wrong one.
            'wrong_language' => array_values(array_filter(
                preg_split('/\n{2,}/', implode("\n\n", $sent), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $s): bool => Judge::isWrongLanguage($case['language'], $s),
            )),
            'forbidden' => Judge::forbidden($case['forbid'], $sent),
            'turns' => $turns, 'replies' => $replies, 'requests' => $requests, 'reading' => $reading,
        ];
    }

    /** @param  array<string, mixed>  $result */
    protected static function stopsTheRun(array $result): bool
    {
        return in_array($result['failure'], self::STOPPING, true);
    }
}
