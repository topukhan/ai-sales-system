<?php

declare(strict_types=1);

namespace App\Application\Deliveries\Jobs;

use App\Application\Deliveries\DeliverySender;
use App\Application\Messaging\RecordJob;

/** Sends the next waiting message of one chat. */
final class SendMessagesJob extends RecordJob
{
    protected function table(): string
    {
        return 'conversations';
    }

    public function handle(DeliverySender $sender): void
    {
        $sender->sendNext($this->recordId);
    }
}
