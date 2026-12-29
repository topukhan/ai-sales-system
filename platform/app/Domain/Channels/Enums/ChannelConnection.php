<?php

declare(strict_types=1);

namespace App\Domain\Channels\Enums;

/** What the channel itself said about the page and its access token. */
enum ChannelConnection: string
{
    /** Nobody proved yet that the shop controls it. It neither receives nor sends. */
    case Unconfirmed = 'unconfirmed';
    case Confirmed = 'confirmed';
    /** Confirmed before, but the channel does not accept the token any more. It receives; what is to be sent waits. */
    case NeedsReconnect = 'needs_reconnect';
}
