<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Models\MessageDelivery;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeMeta;
use Tests\Support\SendsWebhooks;

/** One shop with a Messenger page. The queue runs at once, a fixed text answers, and there is no quiet time. */
abstract class MessagingTestCase extends PlatformTestCase
{
    use SendsWebhooks;

    protected const REPLY = 'Thank you, we will look into it.';

    /** @var array<string, mixed> */
    protected array $a;

    protected string $page;

    protected FakeMeta $meta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->seedTenantFixture('msg');
        $this->page = $this->a['channel']->external_identifier;
        $this->meta = $this->fakeMeta();
        $this->meta->knowsPage($this->page, 'fake-token-msg');
        // The chat of the fixture is not needed: these customers write for the first time.
        $this->a['order']->delete();
        $this->a['conversation']->delete();
        config()->set(['messaging.auto_reply' => 'fixed', 'messaging.auto_reply_text' => self::REPLY, 'messaging.quiet_seconds' => 0]);
    }

    protected function messenger(mixed ...$events): TestResponse
    {
        return $this->webhook('messenger', self::page($this->page, ...$events));
    }

    /** @return array<string, mixed> The list as the owner's browser gets it. */
    protected function inbox(): array
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->getJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations")->assertOk()->json();
    }

    /** @return array<string, mixed> One chat as the owner's browser gets it. */
    protected function chat(?int $conversationId = null): array
    {
        $conversationId ??= $this->inbox()['data'][0]['id'];

        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->getJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$conversationId}")->assertOk()->json();
    }

    /** @return list<string> What the owner sees, for example "customer: Hello". */
    protected function lines(?int $conversationId = null): array
    {
        return array_map(static fn (array $m): string => "{$m['role']}: {$m['body']}", $this->chat($conversationId)['messages']);
    }

    protected function setChat(string $status, ?int $conversationId = null): void
    {
        $conversationId ??= (int) Conversation::query()->latest('id')->value('id');
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->patchJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$conversationId}/status", ['status' => $status])->assertOk();
    }

    /**
     * What Meta sends back to the page about a message it took.
     *
     * @param  array{body: array<string, mixed>, message_id: string}  $request
     * @param  array<string, mixed>  $message  Replaces fields of the message.
     * @return array<string, mixed>
     */
    protected function echoOf(array $request, array $message = []): array
    {
        return ['sender' => ['id' => $this->page], 'recipient' => $request['body']['recipient'], 'timestamp' => now()->getTimestampMs(), 'message' => $message + [
            'mid' => $request['message_id'], 'text' => $request['body']['message']['text'], 'metadata' => $request['body']['message']['metadata'],
            'is_echo' => true, 'app_id' => (int) FakeMeta::APP_ID,
        ]];
    }

    /** @return array<string, mixed> The page inbox of Facebook sends no reference of ours. */
    protected static function answersOnFacebook(string $customer, string $mid, string $text = 'We are here.', ?int $atMs = null): array
    {
        return ['sender' => ['id' => 'page'], 'recipient' => ['id' => $customer], 'timestamp' => $atMs ?? now()->getTimestampMs(),
            'message' => ['mid' => $mid, 'text' => $text, 'is_echo' => true, 'app_id' => 26390203743090]];
    }

    /** @return list<string> The state of everything we ever wrote to customers. */
    protected function states(): array
    {
        return MessageDelivery::query()->orderBy('id')->toBase()->pluck('state')->all();
    }

    /** @return list<?string> What the newest chat says about the sending of each message. */
    protected function labels(): array
    {
        return array_map(static fn (array $m): ?string => $m['delivery']['label'] ?? null, $this->chat()['messages']);
    }

    /** @return array{string, string, ?string} Who handles the newest chat, whom it waits for, and why. */
    protected function summary(): array
    {
        $chat = $this->chat()['conversation'];

        return [$chat['handling_mode'], $chat['inbox_status'], $chat['waiting_reason']];
    }

    /** @return list<array<string, mixed>> What the audit log says about an event. */
    protected function audit(string $event): array
    {
        return AuditLog::query()->where('event', $event)->orderBy('id')->get()->pluck('metadata')->all();
    }

    /** The scheduler runs every few minutes, as on a server. */
    protected function timePasses(int $times = 3): void
    {
        foreach (range(1, $times) as $_) {
            $this->travel(3)->minutes();
            $this->artisan('messages:sweep')->assertSuccessful();
        }
    }

    protected function replies(): int
    {
        return Message::query()->where('role', 'assistant')->count();
    }

    /**
     * A worker with a queue in the database, until there is nothing it may do yet. It runs in the process of all tests,
     * whose memory has nothing to do with the limit of a real worker.
     */
    protected function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024])->assertSuccessful();
    }

    /** Runs what the scheduler starts at this moment, in this process. */
    protected function runDueCommands(): void
    {
        foreach (Schedule::dueEvents($this->app) as $event) {
            $name = (string) preg_replace('/^.*artisan[\'"]? /', '', (string) $event->command);
            $this->artisan($name)->assertSuccessful();
        }
    }

    /** The first attempt was refused for now, so the reply waits for the next one. */
    protected function replyWaits(): void
    {
        $this->meta->plan(FakeMeta::refuse(613));
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->assertSame(['failed_retryable'], $this->states());
    }

    protected function replyAsPerson(string $text): TestResponse
    {
        $chatId = Conversation::query()->latest('id')->value('id');

        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$chatId}/replies", ['body' => $text])->assertCreated();
    }
}
