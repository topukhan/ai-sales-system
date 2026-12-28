<?php

declare(strict_types=1);

namespace App\Console\Messaging;

use App\Application\Messaging\MessagingSettings;
use App\Application\Messaging\SettingWarning;
use App\Application\Messaging\UnfinishedWork;
use Illuminate\Console\Command;

/** Every minute. Finishes what a crash or a queue that was down left behind. */
final class SweepMessages extends Command
{
    protected $signature = 'messages:sweep';

    protected $description = 'Hand out saved events, replies and messages to customers that are not finished yet';

    public function handle(UnfinishedWork $work, MessagingSettings $settings): int
    {
        array_map(SettingWarning::log(...), $settings->problems());

        $done = $work->handOut();
        $this->info("Handed out {$done['events']} events, {$done['replies']} replies and {$done['messages']} messages to customers. Apologies for a long wait: {$done['apologies']}. Gave up {$done['given_up']}.");

        return self::SUCCESS;
    }
}
