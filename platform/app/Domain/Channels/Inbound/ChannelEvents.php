<?php

declare(strict_types=1);

namespace App\Domain\Channels\Inbound;

/** The events of one webhook that belong to one page or phone number. */
final class ChannelEvents
{
    /** @var list<InboundEvent> */
    public array $events = [];

    /** Events without a sender or an ID. They cannot be saved, and must not stop the others. */
    public int $broken = 0;

    /** @var array<string, string> Our message ID at the channel => what the channel reports about it. */
    public array $deliveryStatuses = [];

    public function __construct(public readonly string $externalIdentifier) {}

    public function add(?InboundEvent $event): void
    {
        if ($event === null) {
            $this->broken++;
        } else {
            $this->events[] = $event;
        }
    }
}
