<?php

declare(strict_types=1);

namespace App\Application\Channels\Jobs;

use App\Application\Channels\Inbound\InboundEventProcessor;
use App\Application\Messaging\RecordJob;

final class ProcessInboundEventJob extends RecordJob
{
    protected function table(): string
    {
        return 'webhook_events';
    }

    public function handle(InboundEventProcessor $processor): void
    {
        $processor->process($this->recordId);
    }
}
