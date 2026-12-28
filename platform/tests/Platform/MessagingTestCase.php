<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Testing\TestResponse;
use Tests\Support\SendsWebhooks;

/** One shop with a Messenger page. The queue runs at once, a fixed text answers, and there is no quiet time. */
abstract class MessagingTestCase extends PlatformTestCase
{
    use SendsWebhooks;

    protected const REPLY = 'Thank you, we will look into it.';

    /** @var array<string, mixed> */
    protected array $a;

    protected string $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->seedTenantFixture('msg');
        $this->page = $this->a['channel']->external_identifier;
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

    protected function replies(): int
    {
        return Message::query()->where('role', 'assistant')->count();
    }

    /** A worker with a queue in the database, until there is nothing it may do yet. */
    protected function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0])->assertSuccessful();
    }

    /** Runs what the scheduler starts at this moment, in this process. */
    protected function runDueCommands(): void
    {
        foreach (Schedule::dueEvents($this->app) as $event) {
            $name = (string) preg_replace('/^.*artisan[\'"]? /', '', (string) $event->command);
            $this->artisan($name)->assertSuccessful();
        }
    }
}
