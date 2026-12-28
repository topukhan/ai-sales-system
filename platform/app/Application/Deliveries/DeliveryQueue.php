<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Deliveries\Jobs\SendMessagesJob;
use App\Application\Messaging\WorkFailed;
use DateTimeInterface;
use Throwable;

/** Makes sending happen soon. When the job is lost, the scheduler finds the delivery. */
final class DeliveryQueue
{
    public function push(int $conversationId, ?DateTimeInterface $at = null): void
    {
        try {
            SendMessagesJob::dispatch($conversationId)->delay($at);
        } catch (Throwable $e) {
            report(WorkFailed::during('Queueing a message to a customer (the scheduler will do it)', $e));
        }
    }
}
