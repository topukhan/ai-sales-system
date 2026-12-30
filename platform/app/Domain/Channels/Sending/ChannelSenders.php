<?php

declare(strict_types=1);

namespace App\Domain\Channels\Sending;

use App\Domain\Channels\Contracts\ChannelSender;
use LogicException;

/** The sender of each type of channel. */
final class ChannelSenders
{
    /** @param  array<string, ChannelSender>  $senders  By type of channel. */
    public function __construct(private readonly array $senders) {}

    public function for(string $type): ChannelSender
    {
        return $this->senders[$type] ?? throw new LogicException("No sender for a channel of type {$type}.");
    }
}
