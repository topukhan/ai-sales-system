<?php

declare(strict_types=1);

namespace App\Domain\Channels\Contracts;

use App\Domain\Channels\Sending\OutgoingMessage;
use App\Domain\Channels\Sending\SendResult;

interface ChannelSender
{
    /**
     * One request to the channel, never repeated in here. It does not throw: whatever is not a clear answer is
     * SendResult::unclear(). Must not be called while a database transaction is open.
     */
    public function send(OutgoingMessage $message): SendResult;
}
