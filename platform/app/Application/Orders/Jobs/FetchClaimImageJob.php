<?php

declare(strict_types=1);

namespace App\Application\Orders\Jobs;

use App\Application\Messaging\RecordJob;
use App\Application\Orders\ClaimImages;

final class FetchClaimImageJob extends RecordJob
{
    protected function table(): string
    {
        return 'order_payment_submissions';
    }

    public function handle(ClaimImages $images): void
    {
        $images->fetch($this->recordId);
    }
}
