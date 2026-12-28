<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Tenancy\Models\ShopPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;
use Tests\Support\RunsServer;

/** Only `php artisan schedule:run` and a worker run, as on a server. Nothing calls the apology by hand. */
class HandoffRecoveryTest extends MessagingTestCase
{
    use RunsServer;

    private const APOLOGY = 'Sorry for the wait. Our team has your message and will reply as soon as possible.';

    protected function setUp(): void
    {
        parent::setUp();
        ShopPolicy::query()->create(['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'policy_version' => 1, 'handoff_timeout_minutes' => 15]);
    }

    public function test_the_scheduler_alone_starts_the_apology_and_it_is_sent_once(): void
    {
        $this->nobodyAnswers();
        $this->timePassesAndTheSchedulerWorks();
        $this->assertSame([self::REPLY], $this->meta->texts(), 'Only 10 of 15 minutes are over.');

        foreach (range(1, 3) as $_) {
            $this->timePassesAndTheSchedulerWorks();
        }
        $this->assertSame([self::REPLY, self::APOLOGY], $this->meta->texts());
        $this->assertSame(['human', 'waiting_merchant', null], $this->summary());
        $this->assertSame('apology_sent', $this->chat()['conversation']['timeout_apology_status']);
    }

    /** @return array<string, array{string, int}> Where the scheduler dies, and how many apologies are saved then. */
    public static function deaths(): array
    {
        return ['before the apology is saved' => ['apology written', 0], 'after the apology is saved' => ['apology saved', 1]];
    }

    #[DataProvider('deaths')]
    public function test_a_scheduler_that_dies_leads_to_one_apology(string $step, int $saved): void
    {
        $this->nobodyAnswers();
        $this->minutesPass(20);
        $this->assertTrue(AppProcess::artisan(['messages:sweep'], self::SERVER, $step)->wasKilled());
        $this->assertSame($saved, Message::query()->where('role', 'system')->count());

        $this->timePassesAndTheSchedulerWorks();
        $this->timePassesAndTheSchedulerWorks();
        $this->assertSame([self::REPLY, self::APOLOGY], $this->meta->texts());
        $this->assertNotNull(HandoffEpisode::query()->sole()->apology_sent_at);
    }

    private function nobodyAnswers(): void
    {
        AppProcess::webhook($this->hello(), self::SERVER)->answer();
        $this->workerRuns();
        $this->setChat('human');
    }
}
